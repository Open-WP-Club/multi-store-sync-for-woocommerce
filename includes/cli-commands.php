<?php
/**
 * WP-CLI Commands for WooCommerce Multi-Store Sync
 *
 * Provides CLI interface for managing product synchronization
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Manage WooCommerce Multi-Store product synchronization.
 *
 * ## EXAMPLES
 *
 *     # Sync all products to all stores
 *     $ wp mss sync --all
 *
 *     # Sync a specific product
 *     $ wp mss sync --product=123
 *
 *     # View queue status
 *     $ wp mss queue status
 *
 *     # List configured stores
 *     $ wp mss stores list
 */
class WC_Multi_Store_CLI_Commands extends WP_CLI_Command {

    /**
     * Audit stored remote-product links and optionally repair exact SKU matches.
     *
     * ## OPTIONS
     *
     * --store=<url>
     * : Configured remote store URL.
     *
     * [--repair]
     * : Save unambiguous exact-SKU corrections. Without this flag the command is read-only.
     *
     * [--product=<id>]
     * : Inspect one local product instead of all products with a stored link.
     *
     * ## EXAMPLES
     *
     *     wp mss audit-links --store=https://shop.example.com
     *     wp mss audit-links --store=https://shop.example.com --repair
     *
     * @subcommand audit-links
     */
    public function audit_links($args, $assoc_args): void {
        $store_url = $assoc_args['store'] ?? '';
        $store = WC_Multi_Store_Settings::get_stores()[$store_url] ?? null;
        if (!$store) {
            WP_CLI::error('Specify a configured store using --store.');
        }
        if (isset($assoc_args['product']) && (!ctype_digit((string) $assoc_args['product']) || (int) $assoc_args['product'] <= 0)) {
            WP_CLI::error('The --product value must be a positive product ID.');
        }
        $repair = isset($assoc_args['repair']);
        $client = WC_Multi_Store_API_Client::for_store($store_url, $store);
        $manager = new WC_Multi_Store_Remote_Product_Manager();
        $meta_key = '_mss_remote_id_' . md5($store_url);
        $page = 1;
        $checked = $changed = $errors = 0;
        do {
            $query = new WP_Query([
                'post_type' => 'product',
                'post_status' => 'any',
                'fields' => 'ids',
                'posts_per_page' => 100,
                'paged' => $page++,
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Operator-invoked audit must find products linked to this store; results are paginated.
                'meta_key' => $meta_key,
                'p' => isset($assoc_args['product']) ? absint($assoc_args['product']) : 0,
                'orderby' => 'ID',
                'order' => 'ASC',
            ]);
            foreach ($query->posts as $id) {
                $product = wc_get_product($id);
                $old_id = WC_Multi_Store_Remote_Product_Manager::get_stored_remote_id((int) $id, $store_url);
                if (!$product || !$old_id) {
                    continue;
                }
                $checked++;
                if ($product->get_sku() === '') {
                    $errors++;
                    WP_CLI::warning(sprintf('Product #%d: empty SKU; review manually.', $id));
                    continue;
                }
                // No metadata or cache mutations during inspection.
                $remote = $manager->find_remote_product($client, $product, 'sku', $store_url, true, false);
                if (is_wp_error($remote) || !$remote) {
                    $errors++;
                    WP_CLI::warning(sprintf('Product #%d (%s): %s', $id, $product->get_sku(), is_wp_error($remote) ? $remote->get_error_message() : 'No exact remote SKU match.'));
                    continue;
                }
                $new_id = (int) $remote['id'];
                if ($new_id === $old_id) {
                    continue;
                }
                if ($repair && WC_Multi_Store_Remote_Product_Manager::get_stored_remote_id((int) $id, $store_url) === $old_id) {
                    WC_Multi_Store_Remote_Product_Manager::save_remote_product_id((int) $id, $store_url, $new_id);
                    if (WC_Multi_Store_Remote_Product_Manager::get_stored_remote_id((int) $id, $store_url) !== $new_id) {
                        $errors++;
                        WP_CLI::warning(sprintf('Product #%d: failed to save repaired link.', $id));
                        continue;
                    }
                    WC_Multi_Store_Cache_Manager::delete_remote_product($store_url, $product->get_sku(), 'sku');
                    $changed++;
                    WP_CLI::log(sprintf('Repaired product #%d (%s): %d -> %d', $id, $product->get_sku(), $old_id, $new_id));
                } else {
                    WP_CLI::log(sprintf('Product #%d (%s): stored %d, exact SKU match %d%s', $id, $product->get_sku(), $old_id, $new_id, $repair ? ' (link changed concurrently; skipped)' : ''));
                }
            }
        } while (count($query->posts) === 100 && empty($assoc_args['product']));
        WP_CLI::log(sprintf('Checked %d products; repaired %d links; %d need review. %s', $checked, $changed, $errors, $repair ? '' : 'Read-only: use --repair to save exact SKU matches.'));
    }

    /**
     * Sync products to remote stores.
     *
     * ## OPTIONS
     *
     * [--all]
     * : Sync all published products.
     *
     * [--product=<id>]
     * : Sync a specific product by ID.
     *
     * [--sku=<sku>]
     * : Sync a specific product by SKU.
     *
     * [--category=<id_or_slug>]
     * : Sync all products in a category (and its children) by ID or slug.
     *
     * [--[no-]children]
     * : With --category, include products of child categories (default). Use --no-children to skip them.
     *
     * [--store=<url>]
     * : Sync only to a specific store URL.
     *
     * [--type=<sync_type>]
     * : Sync type: full_product, price_quantity, price_quantity_categories, quantity.
     * ---
     * default: full_product
     * options:
     *   - full_product
     *   - price_quantity
     *   - price_quantity_categories
     *   - quantity
     * ---
     *
     * [--dry-run]
     * : Preview what would be synced without actually syncing.
     *
     * ## EXAMPLES
     *
     *     wp mss sync --all
     *     wp mss sync --product=123
     *     wp mss sync --sku=ABC-001 --type=quantity
     *     wp mss sync --category=shoes
     *     wp mss sync --category=42 --type=price_quantity --no-children
     *     wp mss sync --all --store=https://shop2.example.com
     *     wp mss sync --all --dry-run
     *
     * @subcommand sync
     */
    public function sync($args, $assoc_args) {
        $settings = WC_Multi_Store_Settings::get_settings();

        if (!$settings['enabled']) {
            WP_CLI::warning(__('Sync is currently disabled in settings. Proceeding anyway via CLI.', 'multi-store-sync-for-woocommerce'));
        }

        $sync_type = $assoc_args['type'] ?? 'full_product';
        $dry_run = isset($assoc_args['dry-run']);
        $store_filter = $assoc_args['store'] ?? null;
        if ($store_filter !== null && !WC_Multi_Store_Settings::get_store(rtrim($store_filter, '/'))) {
            /* translators: Store URL. */
            WP_CLI::error(sprintf(__('Store "%s" not found.', 'multi-store-sync-for-woocommerce'), $store_filter));
        }

        // Determine products to sync
        $product_ids = [];

        if (isset($assoc_args['product'])) {
            $product = wc_get_product((int) $assoc_args['product']);
            if (!$product) {
                /* translators: Product ID. */
                WP_CLI::error(sprintf(__('Product ID %d not found.', 'multi-store-sync-for-woocommerce'), $assoc_args['product']));
            }
            $product_ids[] = $product->get_id();
        } elseif (isset($assoc_args['sku'])) {
            $product_id = wc_get_product_id_by_sku($assoc_args['sku']);
            if (!$product_id) {
                /* translators: Product SKU. */
                WP_CLI::error(sprintf(__('Product with SKU "%s" not found.', 'multi-store-sync-for-woocommerce'), $assoc_args['sku']));
            }
            $product_ids[] = $product_id;
        } elseif (isset($assoc_args['category'])) {
            $id_or_slug = $assoc_args['category'];
            $term = WC_Multi_Store_Category_Sync::resolve_term($id_or_slug);
            if (!$term) {
                /* translators: Category ID or slug. */
                WP_CLI::error(sprintf(__('Category "%s" not found.', 'multi-store-sync-for-woocommerce'), $id_or_slug));
            }
            // WP-CLI reads --no-children as children=false.
            $include_children = (bool) \WP_CLI\Utils\get_flag_value($assoc_args, 'children', true);
            $product_ids = WC_Multi_Store_Category_Sync::get_product_ids($term->term_id, $include_children);
            if (empty($product_ids)) {
                /* translators: Category name. */
                WP_CLI::error(sprintf(__('No published products found in category "%s".', 'multi-store-sync-for-woocommerce'), $term->name));
            }
            WP_CLI::log(sprintf(
                /* translators: 1: category name, 2: number of products, 3: child-category note. */
                __('Category "%1$s" — %2$d product(s)%3$s', 'multi-store-sync-for-woocommerce'),
                $term->name,
                count($product_ids),
                $include_children ? __(' (incl. children)', 'multi-store-sync-for-woocommerce') : ''
            ));
        } elseif (isset($assoc_args['all'])) {
            $product_ids = wc_get_products([
                'status' => 'publish',
                'limit' => -1,
                'return' => 'ids',
            ]);

            if (empty($product_ids)) {
                WP_CLI::error(__('No published products found.', 'multi-store-sync-for-woocommerce'));
            }
        } else {
            WP_CLI::error(__('Please specify --all, --product=<id>, --sku=<sku>, or --category=<id_or_slug>.', 'multi-store-sync-for-woocommerce'));
        }

        $count = count($product_ids);

        if ($dry_run) {
            /* translators: 1: number of products, 2: sync type. */
            WP_CLI::log(sprintf(__('Dry run: Would sync %1$d product(s) with type "%2$s".', 'multi-store-sync-for-woocommerce'), $count, $sync_type));

            $stores = WC_Multi_Store_Settings::get_active_stores();
            if ($store_filter) {
                $stores = array_filter($stores, fn($url) => $url === rtrim($store_filter, '/'), ARRAY_FILTER_USE_KEY);
            }

            foreach ($stores as $url => $config) {
                WP_CLI::log(sprintf('  -> %s', $url));
            }
            /* translators: 1: number of products, 2: number of stores. */
            WP_CLI::success(sprintf(__('Dry run complete. %1$d product(s) would be queued to %2$d store(s).', 'multi-store-sync-for-woocommerce'), $count, count($stores)));
            return;
        }

        /* translators: Number of products being queued for sync. */
        WP_CLI::log(sprintf(__('Queuing %d product(s) for sync...', 'multi-store-sync-for-woocommerce'), $count));

        $progress = \WP_CLI\Utils\make_progress_bar(__('Queuing products', 'multi-store-sync-for-woocommerce'), $count);
        $queued = 0;

        foreach ($product_ids as $product_id) {
            $added = WC_MSS()->queue_manager->add_product(
                $product_id,
                'wp_cli',
                WC_Multi_Store_Queue_Manager::PRIORITY_NORMAL,
                $sync_type,
                $store_filter !== null ? rtrim($store_filter, '/') : null
            );
            $queued += $added;
            $progress->tick();
        }

        $progress->finish();
        /* translators: 1: number of queue items, 2: number of products. */
        WP_CLI::success(sprintf(__('Queued %1$d item(s) for %2$d product(s).', 'multi-store-sync-for-woocommerce'), $queued, $count));
    }

    /**
     * Manage the sync queue.
     *
     * ## OPTIONS
     *
     * <action>
     * : Action to perform.
     * ---
     * options:
     *   - status
     *   - process
     *   - clear
     *   - retry
     * ---
     *
     * [--batch-size=<size>]
     * : Number of items to process per batch (for 'process' action).
     * ---
     * default: 30
     * ---
     *
     * [--verbose]
     * : Show per-item progress while processing.
     *
     * [--yes]
     * : Answer yes to the confirmation message.
     *
     * ## EXAMPLES
     *
     *     wp mss queue status
     *     wp mss queue process --batch-size=50
     *     wp mss queue process --verbose
     *     wp mss queue clear --yes
     *     wp mss queue retry
     *
     * @subcommand queue
     */
    public function queue($args, $assoc_args) {
        $action = $args[0];

        switch ($action) {
            case 'status':
                $stats = WC_Multi_Store_Queue_Table::get_stats();
                WP_CLI::log(__('Queue Status:', 'multi-store-sync-for-woocommerce'));
                $table = [];
                foreach ($stats as $status => $count) {
                    $table[] = ['Status' => ucfirst($status), 'Count' => $count];
                }
                WP_CLI\Utils\format_items('table', $table, ['Status', 'Count']);

                $stores = WC_Multi_Store_Settings::get_active_stores();
                if (!empty($stores)) {
                    $cb_rows = [];
                    foreach ($stores as $url => $config) {
                        $cb = WC_Multi_Store_Circuit_Breaker::get_status($url);
                        $host = wp_parse_url($url, PHP_URL_HOST) ?: $url;
                        $cb_rows[] = [
                            'Store'              => $host,
                            'Circuit'            => $cb['open'] ? WP_CLI::colorize('%ROPEN%n') : WP_CLI::colorize('%GCLOSED%n'),
                            'Consecutive Errors' => $cb['consecutive_errors'],
                            'Resumes In'         => $cb['open'] ? ceil($cb['seconds_remaining'] / 60) . ' min' : '-',
                        ];
                    }
                    WP_CLI::log('');
                    WP_CLI::log(__('Circuit Breaker Status:', 'multi-store-sync-for-woocommerce'));
                    WP_CLI\Utils\format_items('table', $cb_rows, ['Store', 'Circuit', 'Consecutive Errors', 'Resumes In']);
                }
                break;

            case 'process':
                $batch_size = (int) ($assoc_args['batch-size'] ?? 30);
                $verbose    = isset($assoc_args['verbose']);
                /* translators: Number of queue items to process in a batch. */
                WP_CLI::log(sprintf(__('Processing queue (batch size: %d)...', 'multi-store-sync-for-woocommerce'), $batch_size));

                $ok   = 0;
                $fail = 0;
                $item_callback = static function (array $info) use ($verbose, &$ok, &$fail): void {
                    if ($info['status'] === 'success') {
                        $ok++;
                    } elseif ($info['status'] === 'error') {
                        $fail++;
                    }

                    if ($verbose) {
                        $sku   = $info['sku'] ?: "ID:{$info['product_id']}";
                        $store = wp_parse_url($info['store_url'], PHP_URL_HOST) ?: $info['store_url'];
                        $pfx   = sprintf('[%3d/%3d]', $info['index'], $info['total']);

                        switch ($info['status']) {
                            case 'success':
                                WP_CLI::log(WP_CLI::colorize("%G{$pfx} ✓ {$sku} → {$store}%n"));
                                break;
                            case 'error':
                                WP_CLI::log(WP_CLI::colorize("%R{$pfx} ✗ {$sku} → {$store}  {$info['message']}%n"));
                                break;
                            case 'skipped':
                                WP_CLI::log(WP_CLI::colorize("%Y{$pfx} ~ {$sku} → {$store}  {$info['message']}%n"));
                                break;
                        }
                    } elseif ($info['index'] % 15 === 0 || $info['index'] === $info['total']) {
                        WP_CLI::log(sprintf(
                            '[%d/%d] %d success, %d errors',
                            $info['index'],
                            $info['total'],
                            $ok,
                            $fail
                        ));
                    }
                };

                $result = WC_MSS()->queue_manager->process_queue($batch_size, $item_callback);

                if ($result['status'] === 'empty') {
                    WP_CLI::success(__('Queue is empty, nothing to process.', 'multi-store-sync-for-woocommerce'));
                } elseif ($result['status'] === 'skipped') {
                    WP_CLI::warning(__('Queue processor is already running.', 'multi-store-sync-for-woocommerce'));
                } else {
                    WP_CLI::success(sprintf(
                        /* translators: 1: number of processed items, 2: successful items, 3: failed items, 4: remaining items. */
                        __('Processed %1$d item(s): %2$d success, %3$d errors, %4$d remaining.', 'multi-store-sync-for-woocommerce'),
                        $result['processed'],
                        $result['success'],
                        $result['errors'],
                        $result['remaining']
                    ));
                }
                break;

            case 'clear':
                WP_CLI::confirm(__('Are you sure you want to clear the entire queue?', 'multi-store-sync-for-woocommerce'), $assoc_args);
                $cleared = WC_MSS()->queue_manager->clear_queue();
                /* translators: Number of queue items removed. */
                WP_CLI::success(sprintf(__('Queue cleared. %s item(s) removed.', 'multi-store-sync-for-woocommerce'), $cleared ?: 0));
                break;

            case 'retry':
                $retried = WC_Multi_Store_Queue_Table::retry_failed_items();
                /* translators: Number of failed queue items reset to pending. */
                WP_CLI::success(sprintf(__('%s failed item(s) reset to pending.', 'multi-store-sync-for-woocommerce'), $retried ?: 0));
                break;
        }
    }

    /**
     * Manage configured stores.
     *
     * ## OPTIONS
     *
     * <action>
     * : Action to perform.
     * ---
     * options:
     *   - list
     *   - test
     *   - reset
     * ---
     *
     * [--store=<url>]
     * : Store URL (required for 'test' and 'reset' actions).
     *
     * [--format=<format>]
     * : Output format.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     *   - csv
     * ---
     *
     * ## EXAMPLES
     *
     *     wp mss stores list
     *     wp mss stores list --format=json
     *     wp mss stores test --store=https://shop2.example.com
     *     wp mss stores reset --store=https://shop2.example.com
     *
     * @subcommand stores
     */
    public function stores($args, $assoc_args) {
        $action = $args[0];

        switch ($action) {
            case 'list':
                $stores = WC_Multi_Store_Settings::get_stores();
                $format = $assoc_args['format'] ?? 'table';

                if (empty($stores)) {
                    WP_CLI::log(__('No stores configured.', 'multi-store-sync-for-woocommerce'));
                    return;
                }

                $table = [];
                foreach ($stores as $url => $config) {
                    $table[] = [
                        'URL' => $url,
                        'Status' => $config['status'] ?? 'inactive',
                        'Auth' => $config['auth_method'] ?? 'basic_auth',
                        'Excluded Categories' => count($config['exclude_categories'] ?? []),
                        'Excluded Tags' => count($config['exclude_tags'] ?? []),
                    ];
                }

                WP_CLI\Utils\format_items($format, $table, ['URL', 'Status', 'Auth', 'Excluded Categories', 'Excluded Tags']);
                break;

            case 'test':
                $store_url = $assoc_args['store'] ?? null;
                if (!$store_url) {
                    WP_CLI::error(__('Please specify --store=<url>.', 'multi-store-sync-for-woocommerce'));
                }

                $store_url = rtrim($store_url, '/');
                $store = WC_Multi_Store_Settings::get_store($store_url);

                if (!$store) {
                    /* translators: Store URL. */
                    WP_CLI::error(sprintf(__('Store "%s" not found.', 'multi-store-sync-for-woocommerce'), $store_url));
                }

                /* translators: Store URL. */
                WP_CLI::log(sprintf(__('Testing connection to %s...', 'multi-store-sync-for-woocommerce'), $store_url));

                // Same check as the health check: records the result for the dashboard too.
                $result = (new WC_Multi_Store_Health_Check())->check_and_update_store($store_url);
                if (empty($result['healthy'])) {
                    /* translators: Connection error message. */
                    WP_CLI::error(sprintf(__('Connection failed: %s', 'multi-store-sync-for-woocommerce'), $result['message'] ?? ''));
                } else {
                    /* translators: Store URL. */
                    WP_CLI::success(sprintf(__('Connection to %s successful.', 'multi-store-sync-for-woocommerce'), $store_url));
                }
                break;

            case 'reset':
                $store_url = $assoc_args['store'] ?? null;
                if (!$store_url) {
                    WP_CLI::error(__('Please specify --store=<url>.', 'multi-store-sync-for-woocommerce'));
                }
                $store_url = rtrim($store_url, '/');
                WC_Multi_Store_Circuit_Breaker::reset($store_url);
                /* translators: Store URL. */
                WP_CLI::success(sprintf(__('Circuit breaker reset for %s. Requests will resume immediately.', 'multi-store-sync-for-woocommerce'), $store_url));
                break;
        }
    }

    /**
     * Run stock verification against remote stores.
     *
     * [--store=<url>]
     * : Verify only a specific store.
     *
     * [--limit=<number>]
     * : Limit number of products to verify.
     * ---
     * default: 0
     * ---
     *
     * ## EXAMPLES
     *
     *     wp mss verify
     *     wp mss verify --store=https://shop2.example.com
     *     wp mss verify --limit=100
     *
     * @subcommand verify
     */
    public function verify($args, $assoc_args) {
        $limit = (int) ($assoc_args['limit'] ?? 0);
        $store_url = isset($assoc_args['store']) ? rtrim($assoc_args['store'], '/') : null;

        WP_CLI::log(__('Starting stock verification...', 'multi-store-sync-for-woocommerce'));

        $result = WC_Multi_Store_Weekly_Sync_Verifier::run_verification($limit ?: null, $store_url);

        if (isset($result['error'])) {
            WP_CLI::error($result['error']);
        }

        WP_CLI::success(sprintf(
            /* translators: 1: number of products checked, 2: number of discrepancies found. */
            __('Verification complete. %1$d product(s) checked, %2$d discrepancy(ies) found.', 'multi-store-sync-for-woocommerce'),
            $result['products_checked'] ?? 0,
            $result['discrepancies_found'] ?? 0
        ));
    }

    /**
     * View sync history and statistics.
     *
     * ## OPTIONS
     *
     * [--days=<days>]
     * : Show stats for last N days.
     * ---
     * default: 7
     * ---
     *
     * [--status=<status>]
     * : Filter by status: success, error.
     *
     * [--limit=<limit>]
     * : Number of recent records to show.
     * ---
     * default: 20
     * ---
     *
     * [--format=<format>]
     * : Output format.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     *   - csv
     * ---
     *
     * ## EXAMPLES
     *
     *     wp mss history
     *     wp mss history --days=30
     *     wp mss history --status=error --limit=50
     *
     * @subcommand history
     */
    public function history($args, $assoc_args) {
        $days = (int) ($assoc_args['days'] ?? 7);
        $limit = (int) ($assoc_args['limit'] ?? 20);
        $status = $assoc_args['status'] ?? null;
        $format = $assoc_args['format'] ?? 'table';

        // Show statistics summary
        $stats = WC_Multi_Store_Sync_History::get_statistics(['days' => $days]);
        $overall = $stats['overall'];

        /* translators: Number of days included in the sync statistics. */
        WP_CLI::log(sprintf(__('Sync Statistics (last %d days):', 'multi-store-sync-for-woocommerce'), $days));
        WP_CLI::log(sprintf('  Total syncs: %s', $overall['total_syncs']));
        WP_CLI::log(sprintf('  Successful: %s', $overall['successful_syncs']));
        WP_CLI::log(sprintf('  Failed: %s', $overall['failed_syncs']));
        WP_CLI::log(sprintf('  Success rate: %s%%', $overall['success_rate']));
        WP_CLI::log(sprintf('  Avg duration: %sms', round($overall['avg_duration_ms'] ?? 0)));
        WP_CLI::log('');

        // Show recent history
        $history_args = [
            'limit' => $limit,
            'offset' => 0,
        ];
        if ($status) {
            $history_args['status'] = $status;
        }

        $history = WC_Multi_Store_Sync_History::get_history($history_args);

        if (empty($history['results'])) {
            WP_CLI::log(__('No sync history found.', 'multi-store-sync-for-woocommerce'));
            return;
        }

        $table = [];
        foreach ($history['results'] as $record) {
            $table[] = [
                'Date' => $record['created_at'],
                'SKU' => $record['product_sku'] ?: '-',
                'Store' => wp_parse_url($record['store_url'], PHP_URL_HOST) ?: $record['store_url'],
                'Type' => $record['sync_type'],
                'Status' => $record['status'],
                'Duration' => ($record['duration_ms'] ?? 0) . 'ms',
            ];
        }

        WP_CLI\Utils\format_items($format, $table, ['Date', 'SKU', 'Store', 'Type', 'Status', 'Duration']);
    }

    /**
     * Export or import plugin configuration.
     *
     * ## OPTIONS
     *
     * <action>
     * : Action to perform.
     * ---
     * options:
     *   - export
     *   - import
     * ---
     *
     * [--file=<path>]
     * : File path for export/import.
     *
     * [--include-keys]
     * : Include API keys in export (they are excluded by default for security).
     *
     * [--yes]
     * : Answer yes to the confirmation message.
     *
     * ## EXAMPLES
     *
     *     wp mss config export --file=config.json
     *     wp mss config export --file=config.json --include-keys
     *     wp mss config import --file=config.json --yes
     *
     * @subcommand config
     */
    public function config($args, $assoc_args) {
        $action = $args[0];
        $file = $assoc_args['file'] ?? null;

        if (!$file) {
            WP_CLI::error(__('Please specify --file=<path>.', 'multi-store-sync-for-woocommerce'));
        }

        if ($action === 'export') {
            $include_keys = isset($assoc_args['include-keys']);
            $config = WC_Multi_Store_Config_Manager::export($include_keys);
            $json = wp_json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

            if (file_put_contents($file, $json) === false) {
                /* translators: Configuration file path. */
                WP_CLI::error(sprintf(__('Failed to write to %s.', 'multi-store-sync-for-woocommerce'), $file));
            }

            /* translators: Configuration file path. */
            WP_CLI::success(sprintf(__('Configuration exported to %s.', 'multi-store-sync-for-woocommerce'), $file));

            if (!$include_keys) {
                WP_CLI::log(__('Note: API keys were excluded. Use --include-keys to include them.', 'multi-store-sync-for-woocommerce'));
            }
        } else {
            if (!file_exists($file)) {
                /* translators: Configuration file path. */
                WP_CLI::error(sprintf(__('File not found: %s', 'multi-store-sync-for-woocommerce'), $file));
            }

            $json = file_get_contents($file);
            if ($json === false) {
                /* translators: Configuration file path. */
                WP_CLI::error(sprintf(__('Failed to read file: %s', 'multi-store-sync-for-woocommerce'), $file));
            }
            $config = json_decode($json, true);

            if ($config === null) {
                WP_CLI::error(__('Invalid JSON in config file.', 'multi-store-sync-for-woocommerce'));
            }

            WP_CLI::confirm(__('This will overwrite current settings. Continue?', 'multi-store-sync-for-woocommerce'), $assoc_args);

            $result = WC_Multi_Store_Config_Manager::import($config);

            if (is_wp_error($result)) {
                WP_CLI::error($result->get_error_message());
            }

            WP_CLI::success(__('Configuration imported successfully.', 'multi-store-sync-for-woocommerce'));
        }
    }

    /**
     * View and manage the dead letter queue (permanently failed items).
     *
     * ## OPTIONS
     *
     * <action>
     * : Action to perform.
     * ---
     * options:
     *   - list
     *   - retry
     *   - clear
     *   - stats
     * ---
     *
     * [--id=<id>]
     * : Specific dead letter item ID (for 'retry' action).
     *
     * [--limit=<limit>]
     * : Number of items to show.
     * ---
     * default: 20
     * ---
     *
     * [--format=<format>]
     * : Output format.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     *   - csv
     * ---
     *
     * [--yes]
     * : Answer yes to the confirmation message.
     *
     * ## EXAMPLES
     *
     *     wp mss dlq list
     *     wp mss dlq stats
     *     wp mss dlq retry --id=42
     *     wp mss dlq retry
     *     wp mss dlq clear --yes
     *
     * @subcommand dlq
     */
    public function dlq($args, $assoc_args) {
        $action = $args[0];
        $format = $assoc_args['format'] ?? 'table';

        switch ($action) {
            case 'list':
                $limit = (int) ($assoc_args['limit'] ?? 20);
                $items = WC_Multi_Store_Dead_Letter_Queue::get_items(['limit' => $limit]);

                if (empty($items['results'])) {
                    WP_CLI::log(__('Dead letter queue is empty.', 'multi-store-sync-for-woocommerce'));
                    return;
                }

                $table = [];
                foreach ($items['results'] as $item) {
                    $table[] = [
                        'ID' => $item['id'],
                        'Product ID' => $item['product_id'],
                        'SKU' => $item['product_sku'] ?: '-',
                        'Store' => wp_parse_url($item['store_url'], PHP_URL_HOST) ?: $item['store_url'],
                        'Type' => $item['sync_type'],
                        'Attempts' => $item['attempts'],
                        'Error' => mb_substr($item['last_error'] ?? '', 0, 60),
                        'Failed At' => $item['failed_at'],
                    ];
                }

                WP_CLI\Utils\format_items($format, $table, ['ID', 'Product ID', 'SKU', 'Store', 'Type', 'Attempts', 'Error', 'Failed At']);
                /* translators: Total number of dead letter queue items. */
                WP_CLI::log(sprintf(__('Total: %d item(s)', 'multi-store-sync-for-woocommerce'), $items['total']));
                break;

            case 'retry':
                $id = $assoc_args['id'] ?? null;
                if ($id) {
                    $result = WC_Multi_Store_Dead_Letter_Queue::retry_item((int) $id);
                    if ($result) {
                        /* translators: Dead letter queue item ID. */
                        WP_CLI::success(sprintf(__('Item %d re-queued for processing.', 'multi-store-sync-for-woocommerce'), $id));
                    } else {
                        /* translators: Dead letter queue item ID. */
                        WP_CLI::error(sprintf(__('Failed to retry item %d.', 'multi-store-sync-for-woocommerce'), $id));
                    }
                } else {
                    WP_CLI::confirm(__('Retry all items in the dead letter queue?', 'multi-store-sync-for-woocommerce'), $assoc_args);
                    $count = WC_Multi_Store_Dead_Letter_Queue::retry_all();
                    /* translators: Number of dead letter queue items re-queued. */
                    WP_CLI::success(sprintf(__('%d item(s) re-queued for processing.', 'multi-store-sync-for-woocommerce'), $count));
                }
                break;

            case 'clear':
                WP_CLI::confirm(__('Are you sure you want to clear the dead letter queue?', 'multi-store-sync-for-woocommerce'), $assoc_args);
                $cleared = WC_Multi_Store_Dead_Letter_Queue::clear_all();
                /* translators: Number of dead letter queue items cleared. */
                WP_CLI::success(sprintf(__('Cleared %d item(s) from dead letter queue.', 'multi-store-sync-for-woocommerce'), $cleared));
                break;

            case 'stats':
                $stats = WC_Multi_Store_Dead_Letter_Queue::get_stats();
                WP_CLI::log(__('Dead Letter Queue Statistics:', 'multi-store-sync-for-woocommerce'));
                $table = [];
                foreach ($stats as $key => $value) {
                    $table[] = ['Metric' => ucwords(str_replace('_', ' ', $key)), 'Value' => $value];
                }
                WP_CLI\Utils\format_items('table', $table, ['Metric', 'Value']);
                break;
        }
    }
}
