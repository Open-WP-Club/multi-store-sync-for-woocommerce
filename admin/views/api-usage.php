<?php
/**
 * API Usage Dashboard View
 *
 * @package WC_Multi_Store_Sync
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

// Get stores
$stores = WC_Multi_Store_Settings::get_active_stores();

// Read-only GET filters; they only select dashboard data and do not change state.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only dashboard filter.
$days = isset($_GET['days']) ? absint(wp_unslash($_GET['days'])) : 30;
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only dashboard filter.
$store_filter = isset($_GET['store_url']) ? sanitize_text_field(wp_unslash($_GET['store_url'])) : '';

$args = [
    'start_date' => date('Y-m-d', strtotime("-{$days} days")),
    'end_date' => date('Y-m-d'),
];

if ($store_filter) {
    $args['store_url'] = $store_filter;
}

// Get statistics
$stats = WC_Multi_Store_API_Usage_Tracker::get_statistics($args);
$usage_by_store = WC_Multi_Store_API_Usage_Tracker::get_usage_by_store($args);
$usage_by_endpoint = WC_Multi_Store_API_Usage_Tracker::get_usage_by_endpoint($args);
$recent_errors = WC_Multi_Store_API_Usage_Tracker::get_recent_errors(10);
$store_overview = WC_Multi_Store_API_Monitor::get_overview();
$monitor_state = WC_Multi_Store_API_Monitor::get_state();

?>

<div class="wrap wc-mss-api-usage wc-mss-page">
    <h1><?php esc_html_e('API Usage Dashboard', 'multi-store-sync-for-woocommerce'); ?></h1>

    <!-- Store API status -->
    <div class="card wc-mss-card wc-mss-store-status" id="wc-mss-store-status">
        <h2><?php esc_html_e('Store API Status', 'multi-store-sync-for-woocommerce'); ?></h2>
        <p class="description">
            <?php
            esc_html_e('Checked every 15 minutes from recorded API calls, with a test request for stores that have been quiet for 30 minutes. Versions and write access come from the daily health check.', 'multi-store-sync-for-woocommerce');
            if (!empty($monitor_state['checked_at'])) {
                echo ' ';
                /* translators: %s: time since the last check, e.g. "5 mins". */
                printf(esc_html__('Last check: %s ago.', 'multi-store-sync-for-woocommerce'), esc_html(human_time_diff((int) $monitor_state['checked_at'])));
            }
            ?>
        </p>
        <form method="post" action="" class="wc-mss-toolbar">
            <?php wp_nonce_field('wc_mss_run_api_monitor'); ?>
            <button type="submit" name="wc_mss_run_api_monitor" class="button"><?php esc_html_e('Check now', 'multi-store-sync-for-woocommerce'); ?></button>
        </form>
        <?php if (!empty($store_overview)): ?>
            <?php
            $wc_mss_since = static function (?string $local_mysql): string {
                if (empty($local_mysql)) {
                    return '—';
                }
                /* translators: %s: elapsed time, e.g. "5 mins". */
                return sprintf(__('%s ago', 'multi-store-sync-for-woocommerce'), human_time_diff((int) strtotime($local_mysql), (int) current_time('timestamp')));
            };
            $wc_mss_window = static function (?array $window): string {
                if (empty($window['calls'])) {
                    return __('No calls', 'multi-store-sync-for-woocommerce');
                }
                /* translators: 1: calls, 2: failed calls caused by the store, 3: other failed calls, 4: calls that needed a retry. */
                return sprintf(__('%1$d calls, %2$d store errors, %3$d other errors, %4$d retried', 'multi-store-sync-for-woocommerce'), $window['calls'], $window['store_errors'], $window['errors'] - $window['store_errors'], $window['retried']);
            };
            $list_table = new WC_Multi_Store_Admin_List_Table('api-store-status', [
                'api-store-status-store' => __('Store', 'multi-store-sync-for-woocommerce'),
                'api-store-status-status' => __('Status', 'multi-store-sync-for-woocommerce'),
                'api-store-status-hour' => __('Last hour', 'multi-store-sync-for-woocommerce'),
                'api-store-status-day' => __('Last 24 hours', 'multi-store-sync-for-woocommerce'),
                'api-store-status-latency' => __('Avg response (1 h / usual)', 'multi-store-sync-for-woocommerce'),
                'api-store-status-success' => __('Last success', 'multi-store-sync-for-woocommerce'),
                'api-store-status-error' => __('Last error', 'multi-store-sync-for-woocommerce'),
                'api-store-status-remote' => __('Remote store', 'multi-store-sync-for-woocommerce'),
            ], array_map(static fn($url, $row) => $row + ['store_url' => $url], array_keys($store_overview), $store_overview), static function (array $row) use ($wc_mss_since, $wc_mss_window): void {
                $status_labels = [
                    'ok' => __('OK', 'multi-store-sync-for-woocommerce'),
                    'degraded' => __('Degraded', 'multi-store-sync-for-woocommerce'),
                    'down' => __('Failing', 'multi-store-sync-for-woocommerce'),
                    'unknown' => __('Not checked yet', 'multi-store-sync-for-woocommerce'),
                ];
                $status = isset($status_labels[$row['status']]) ? $row['status'] : 'unknown';
                $last_error = $row['events']['last_error'] ?? null;
                ?>
                <td>
                    <strong><?php echo esc_html($row['name'] !== '' ? $row['name'] : (string) wp_parse_url($row['store_url'], PHP_URL_HOST)); ?></strong>
                    <br><small><?php echo esc_html($row['store_url']); ?></small>
                </td>
                <td>
                    <span class="wc-mss-api-status wc-mss-api-status-<?php echo esc_attr($status); ?>"><?php echo esc_html($status_labels[$status]); ?></span>
                    <?php if (!empty($row['circuit']['open'])): ?>
                        <br><small><?php
                        /* translators: %d: minutes until syncing resumes. */
                        printf(esc_html__('Circuit open, resumes in ~%d min', 'multi-store-sync-for-woocommerce'), (int) ceil($row['circuit']['seconds_remaining'] / 60));
                        ?></small>
                    <?php elseif (!empty($row['circuit']['consecutive_errors'])): ?>
                        <br><small><?php
                        /* translators: %d: consecutive failed queue items. */
                        printf(esc_html__('%d consecutive failures', 'multi-store-sync-for-woocommerce'), (int) $row['circuit']['consecutive_errors']);
                        ?></small>
                    <?php endif; ?>
                    <?php if (!empty($row['reasons'])): ?>
                        <ul class="wc-mss-api-reasons">
                            <?php foreach ($row['reasons'] as $reason): ?>
                                <li><?php echo esc_html($reason); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </td>
                <td><?php echo esc_html($wc_mss_window($row['hour'])); ?></td>
                <td>
                    <?php echo esc_html($wc_mss_window($row['day'])); ?>
                    <?php if (!empty($row['top_errors'])): ?>
                        <br><small><?php echo esc_html(implode(', ', array_map(static fn($e) => $e['code'] . ' ×' . $e['count'], $row['top_errors']))); ?></small>
                    <?php endif; ?>
                </td>
                <td>
                    <?php
                    echo esc_html(!empty($row['hour']['avg_ms']) ? number_format($row['hour']['avg_ms']) . ' ms' : '—');
                    echo ' / ';
                    echo esc_html(!empty($row['baseline']['avg_ms']) ? number_format($row['baseline']['avg_ms']) . ' ms' : '—');
                    ?>
                </td>
                <td><?php echo esc_html($wc_mss_since($row['events']['last_success_at'] ?? null)); ?></td>
                <td>
                    <?php if ($last_error): ?>
                        <?php echo esc_html($wc_mss_since($last_error['created_at'])); ?>
                        <br><code><?php echo esc_html(trim(($last_error['method'] ?? '') . ' ' . ($last_error['endpoint'] ?? ''))); ?></code>
                        <?php if (!empty($last_error['status_code']) || !empty($last_error['error_code'])): ?>
                            <code><?php echo esc_html(trim((!empty($last_error['status_code']) ? 'HTTP ' . $last_error['status_code'] : '') . ' ' . ($last_error['error_code'] ?? ''))); ?></code>
                        <?php endif; ?>
                        <br><small><?php echo esc_html(mb_substr((string) $last_error['error_message'], 0, 200)); ?></small>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </td>
                <td>
                    <?php
                    if (!empty($row['versions'])) {
                        echo esc_html(implode(', ', array_map(static fn($name, $version) => $name . ' ' . $version, array_keys($row['versions']), $row['versions'])));
                    } else {
                        echo '—';
                    }
                    if (!empty($row['version_change']) && (time() - (int) $row['version_change']['at']) < 7 * DAY_IN_SECONDS) {
                        echo '<br><small><strong>';
                        /* translators: 1: version changes, 2: elapsed time. */
                        printf(esc_html__('Updated %2$s ago: %1$s', 'multi-store-sync-for-woocommerce'), esc_html($row['version_change']['summary']), esc_html(human_time_diff((int) $row['version_change']['at'])));
                        echo '</strong></small>';
                    }
                    if ($row['write_ok'] === false) {
                        echo '<br><small><strong>' . esc_html__('API key is read-only', 'multi-store-sync-for-woocommerce') . '</strong></small>';
                    }
                    ?>
                </td>
                <?php
            });
            $list_table->display();
            ?>
        <?php else: ?>
            <p><?php esc_html_e('No active stores.', 'multi-store-sync-for-woocommerce'); ?></p>
        <?php endif; ?>
    </div>

    <!-- Filters -->
    <div class="wc-mss-filters wc-mss-toolbar">
        <form method="get" action="">
            <input type="hidden" name="page" value="wc-settings">
            <input type="hidden" name="tab" value="multi_store_sync">
            <input type="hidden" name="section" value="api-usage">

            <label>
                <?php esc_html_e('Time Period:', 'multi-store-sync-for-woocommerce'); ?>
                <select name="days">
                    <option value="7" <?php selected($days, 7); ?>><?php esc_html_e('Last 7 days', 'multi-store-sync-for-woocommerce'); ?></option>
                    <option value="30" <?php selected($days, 30); ?>><?php esc_html_e('Last 30 days', 'multi-store-sync-for-woocommerce'); ?></option>
                    <option value="90" <?php selected($days, 90); ?>><?php esc_html_e('Last 90 days', 'multi-store-sync-for-woocommerce'); ?></option>
                </select>
            </label>

            <label>
                <?php esc_html_e('Store:', 'multi-store-sync-for-woocommerce'); ?>
                <select name="store_url">
                    <option value=""><?php esc_html_e('All Stores', 'multi-store-sync-for-woocommerce'); ?></option>
                    <?php foreach ($stores as $url => $config): ?>
                        <option value="<?php echo esc_attr($url); ?>" <?php selected($store_filter, $url); ?>>
                            <?php echo esc_html(isset($config['name']) ? $config['name'] : $url); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <button type="submit" class="button"><?php esc_html_e('Apply Filters', 'multi-store-sync-for-woocommerce'); ?></button>
            <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=wc-settings&tab=multi_store_sync&section=api-usage&action=export_csv&days=' . $days), 'wc_mss_export_api_usage')); ?>" class="button">
                <?php esc_html_e('Export CSV', 'multi-store-sync-for-woocommerce'); ?>
            </a>
        </form>

        <?php if ($stats['total_requests'] > 0): ?>
        <form method="post" action="">
            <?php wp_nonce_field('wc_mss_clear_api_usage'); ?>
            <button type="submit" name="wc_mss_clear_api_usage" class="button" onclick="return confirm('<?php esc_attr_e('Are you sure you want to delete all API usage data? This action cannot be undone.', 'multi-store-sync-for-woocommerce'); ?>');">
                <?php esc_html_e('Clear All Data', 'multi-store-sync-for-woocommerce'); ?>
            </button>
        </form>
        <?php endif; ?>
    </div>

    <!-- Statistics Cards -->
    <div class="wc-mss-toolbar">
        <div class="card wc-mss-stat-card">
            <h3><?php esc_html_e('Total Requests', 'multi-store-sync-for-woocommerce'); ?></h3>
            <p><?php echo esc_html(number_format($stats['total_requests'])); ?></p>
        </div>

        <div class="card wc-mss-stat-card">
            <h3><?php esc_html_e('Success Rate', 'multi-store-sync-for-woocommerce'); ?></h3>
            <p>
                <?php echo esc_html(number_format($stats['success_rate'], 2)); ?>%
            </p>
        </div>

        <div class="card wc-mss-stat-card">
            <h3><?php esc_html_e('Avg Response Time', 'multi-store-sync-for-woocommerce'); ?></h3>
            <p><?php echo esc_html(number_format($stats['avg_response_time'])); ?> <span>ms</span></p>
        </div>

        <div class="card wc-mss-stat-card">
            <h3><?php esc_html_e('Data Transferred', 'multi-store-sync-for-woocommerce'); ?></h3>
            <p>
                <?php echo esc_html(size_format($stats['total_data_transferred'], 2)); ?>
            </p>
        </div>
    </div>

    <!-- Daily Trend Chart -->
    <div class="card wc-mss-card">
        <h2><?php esc_html_e('Daily Request Trend', 'multi-store-sync-for-woocommerce'); ?></h2>
        <canvas id="wc-mss-trend-chart"></canvas>
    </div>

    <div class="wc-mss-toolbar">
        <!-- Usage by Store -->
        <div class="card wc-mss-card">
            <h2><?php esc_html_e('Usage by Store', 'multi-store-sync-for-woocommerce'); ?></h2>
            <?php if (!empty($usage_by_store)): ?>
                <?php
        $list_table = new WC_Multi_Store_Admin_List_Table('api-stores', [
            'api-stores-store' => __('Store', 'multi-store-sync-for-woocommerce'),
            'api-stores-requests' => __('Requests', 'multi-store-sync-for-woocommerce'),
            'api-stores-success-rate' => __('Success Rate', 'multi-store-sync-for-woocommerce'),
            'api-stores-avg-time' => __('Avg Time', 'multi-store-sync-for-woocommerce')
        ], $usage_by_store, static function (array $store): void {

            ?>
            <td><?php echo esc_html($store['store_url']); ?></td>
            <td><?php echo esc_html(number_format($store['total_requests'])); ?></td>
            <td>
                <span>
                    <?php echo esc_html(number_format($store['success_rate'], 1)); ?>%
                </span>
            </td>
            <td><?php echo esc_html(number_format($store['avg_response_time'])); ?> ms</td>
            <?php
        });
        $list_table->display();
        ?>
            <?php else: ?>
                <p><?php esc_html_e('No data available.', 'multi-store-sync-for-woocommerce'); ?></p>
            <?php endif; ?>
        </div>

        <!-- Usage by Endpoint -->
        <div class="card wc-mss-card">
            <h2><?php esc_html_e('Top Endpoints', 'multi-store-sync-for-woocommerce'); ?></h2>
            <?php if (!empty($usage_by_endpoint)): ?>
                <?php
        $list_table = new WC_Multi_Store_Admin_List_Table('api-endpoints', [
            'api-endpoints-endpoint' => __('Endpoint', 'multi-store-sync-for-woocommerce'),
            'api-endpoints-method' => __('Method', 'multi-store-sync-for-woocommerce'),
            'api-endpoints-requests' => __('Requests', 'multi-store-sync-for-woocommerce'),
            'api-endpoints-avg-time' => __('Avg Time', 'multi-store-sync-for-woocommerce')
        ], $usage_by_endpoint, static function (array $endpoint): void {

            ?>
            <td><code><?php echo esc_html($endpoint['endpoint']); ?></code></td>
            <td><code><?php echo esc_html($endpoint['method']); ?></code></td>
            <td><?php echo esc_html(number_format($endpoint['total_requests'])); ?></td>
            <td><?php echo esc_html(number_format($endpoint['avg_response_time'])); ?> ms</td>
            <?php
        });
        $list_table->display();
        ?>
            <?php else: ?>
                <p><?php esc_html_e('No data available.', 'multi-store-sync-for-woocommerce'); ?></p>
            <?php endif; ?>
        </div>
    </div>

    <!-- Recent Errors -->
    <?php if (!empty($recent_errors)): ?>
        <div class="card wc-mss-card">
            <h2><?php esc_html_e('Recent Errors', 'multi-store-sync-for-woocommerce'); ?></h2>
            <?php
        $list_table = new WC_Multi_Store_Admin_List_Table('api-errors', [
            'api-errors-time' => __('Time', 'multi-store-sync-for-woocommerce'),
            'api-errors-store' => __('Store', 'multi-store-sync-for-woocommerce'),
            'api-errors-endpoint' => __('Endpoint', 'multi-store-sync-for-woocommerce'),
            'api-errors-code' => __('Code', 'multi-store-sync-for-woocommerce'),
            'api-errors-error' => __('Error', 'multi-store-sync-for-woocommerce')
        ], $recent_errors, static function (array $error): void {

            ?>
            <td><?php echo esc_html(date('M j, Y H:i', strtotime($error['created_at']))); ?></td>
            <td><?php echo esc_html($error['store_url']); ?></td>
            <td><code><?php echo esc_html(trim(($error['method'] ?? '') . ' ' . $error['endpoint'])); ?></code></td>
            <td>
                <?php echo esc_html(trim((!empty($error['status_code']) ? 'HTTP ' . $error['status_code'] : '') . ' ' . ($error['error_code'] ?? ''))); ?>
                <?php if (!empty($error['retries'])): ?>
                    <br><small><?php
                    /* translators: %d: number of retries. */
                    printf(esc_html(_n('%d retry', '%d retries', (int) $error['retries'], 'multi-store-sync-for-woocommerce')), (int) $error['retries']);
                    ?></small>
                <?php endif; ?>
            </td>
            <td><?php echo esc_html($error['error_message']); ?></td>
            <?php
        });
        $list_table->display();
        ?>
        </div>
    <?php endif; ?>

</div>
