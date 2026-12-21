<?php
/**
 * Weekly Verification Scheduler
 * Verification-run orchestration, cron scheduling, async batch machinery, and
 * settings for the weekly sync verifier — extracted from
 * WC_Multi_Store_Weekly_Sync_Verifier, which delegates to this class.
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Weekly_Verification_Scheduler {

    /**
     * Transient key for verification lock (prevents concurrent runs)
     */
    const string VERIFICATION_LOCK = 'wc_mss_verification_running';

    /** Atomic option used as the source of truth for the cross-request lock. */
    const string VERIFICATION_LOCK_OPTION = 'wc_mss_verification_lock';

    /**
     * Transient key for async verification progress
     */
    const string ASYNC_PROGRESS_TRANSIENT = 'wc_mss_async_verification_progress';

    /**
     * Option holding the product-ID list of the current async verification.
     * Kept out of ASYNC_PROGRESS_TRANSIENT because that transient is fully
     * re-serialized on every batch update — up to 50 000 IDs must not ride
     * along in those per-batch writes. Written once at schedule time.
     */
    const string ASYNC_PRODUCTS_OPTION = 'wc_mss_async_verification_products';

    /**
     * Action hook for batch processing
     */
    const string ASYNC_BATCH_HOOK = 'wc_mss_async_verification_batch';

    /**
     * Run a complete sync verification audit
     *
     * @param int|null    $limit_override Override the configured product_limit for this run only (e.g. CLI --limit).
     * @param string|null $store_filter   Restrict to a single store URL (exact key match in the stores option) for this run only (e.g. CLI --store).
     * @return array Report data
     */
    public static function run_verification(?int $limit_override = null, ?string $store_filter = null): array {
        // Check settings first
        $settings = self::get_settings();
        if (!$settings['enabled']) {
            WC_Multi_Store_Logger::write('Weekly verification is disabled in settings, skipping', 'warning');
            return ['error' => 'Verification disabled'];
        }

        if ($limit_override !== null) {
            $settings['product_limit'] = $limit_override;
        }

        // A manual async verification may be mid-flight between batches without
        // holding the sync lock; refuse so the two paths don't audit the catalog
        // concurrently and clobber each other's report.
        $async_progress = get_transient(self::ASYNC_PROGRESS_TRANSIENT);
        if (
            is_array($async_progress)
            && ($async_progress['status'] ?? '') === 'running'
            && (time() - (int) ($async_progress['last_activity'] ?? 0)) < 30 * MINUTE_IN_SECONDS
        ) {
            WC_Multi_Store_Logger::write('Async verification already running, skipping', 'warning');
            return ['error' => 'Verification already running'];
        }

        // Take the shared lock (atomically handles stale lock recovery)
        if (!self::acquire_verification_lock()) {
            WC_Multi_Store_Logger::write('Verification already running, skipping', 'warning');
            return ['error' => 'Verification already running'];
        }

        // Everything below runs under the lock; the finally guarantees release
        // even if a product lookup or remote call throws mid-run.
        try {
        $start_time = microtime(true);

        WC_Multi_Store_Logger::write('Starting weekly sync verification audit');

        // Note: $settings already loaded at start of function

        // Use cached active stores instead of fetching all stores and filtering
        $active_stores = WC_Multi_Store_Settings::get_active_stores();

        if ($store_filter !== null) {
            $active_stores = array_intersect_key($active_stores, [$store_filter => true]);
        }

        if (empty($active_stores)) {
            WC_Multi_Store_Logger::write('No active stores found for verification', 'warning');
            return ['error' => 'No active stores'];
        }

        // Determine which products to verify
        $products = WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher::get_products_to_verify($settings);

        if (empty($products)) {
            WC_Multi_Store_Logger::write('No products found for verification');
            return ['error' => 'No products to verify'];
        }

        WC_Multi_Store_Logger::write(sprintf('Verifying %d products across %d stores', count($products), count($active_stores)));

        // Prime post meta cache for all products at once so get_gallery_image_ids(),
        // get_attributes(), get_stock_quantity() etc. hit WP object cache instead of
        // making individual DB queries per product.
        update_meta_cache('post', $products);

        // Batch-prefetch remote product data ahead of the per-product loop:
        // build a lightweight sku/slug → remote-ID index per store (one
        // catalog stream per store — same memory profile as the ghost-scan
        // index build further down, which already proves this is safe for
        // large catalogs), then hydrate full product data in chunks via a
        // single include= API call per chunk per store instead of one live
        // call per product per store (previously up to products × stores
        // calls in a single run). get_remote_product() transparently falls
        // back to its original per-item live-call behavior for anything this
        // didn't resolve (a store that failed to stream, a mid-chunk API
        // error), so a partial prefetch failure degrades to the old
        // (correct, just slower) behavior rather than skewing results.
        WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher::reset_batch_cache();
        $match_by = WC_Multi_Store_Settings::get_settings()['match_products_by'] ?? 'sku';
        $remote_index = WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher::build_remote_index($active_stores, $match_by);
        foreach (array_chunk($products, WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher::REMOTE_BATCH_FETCH_SIZE) as $chunk) {
            WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher::prefetch_remote_batch_data($chunk, $active_stores, $remote_index, $match_by);
        }

        $report = [
            'started_at' => current_time('mysql'),
            'products_checked' => 0,
            'stores_checked' => count($active_stores),
            'discrepancies_found' => 0,
            'missing_products' => 0,
            'orphan_products' => 0,
            'ghost_products' => 0,
            'stock_mismatches' => 0,
            'price_mismatches' => 0,
            'category_mismatches' => 0,
            'field_mismatches' => 0, // name, status, description, tags, images, attributes, weight, etc.
            'details' => [],
            'stores' => [],
        ];

        // Verify each product
        // Note: Cache is updated immediately when fetching remote product data (in get_remote_product)
        // This ensures cache always has the latest data BEFORE verification comparison
        foreach ($products as $product_id) {
            $product_report = WC_Multi_Store_Weekly_Verification_Comparator::verify_product($product_id, $active_stores, $settings);

            if ($product_report) {
                $report['products_checked']++;

                if (!empty($product_report['discrepancies'])) {
                    $report['discrepancies_found'] += count($product_report['discrepancies']);
                    $report['details'][] = $product_report;
                    WC_Multi_Store_Weekly_Verification_Comparator::tally_discrepancies_by_type($product_report['discrepancies'], $report);
                }
            }

            // Respect batch limits to avoid timeouts
            if ($report['products_checked'] % 50 === 0) {
                WC_Multi_Store_Logger::write(sprintf('Progress: %d/%d products verified', $report['products_checked'], count($products)));
            }
        }

        // Phase 2: reverse scan — find ghost products on each remote store
        $ghost_results = WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher::scan_ghost_products($active_stores, $settings);
        $report['ghost_products'] = count($ghost_results);
        $report['discrepancies_found'] += $report['ghost_products'];
        foreach ($ghost_results as $ghost) {
            $report['details'][] = WC_Multi_Store_Weekly_Verification_Comparator::build_ghost_product_detail($ghost);
        }

        $report['completed_at'] = current_time('mysql');
        $report['duration_seconds'] = round(microtime(true) - $start_time, 2);
        $report['status'] = 'completed';

        // Clear API client pool to free memory
        WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher::clear_api_client_pool();

        // Store report in database
        WC_Multi_Store_Weekly_Verification_Report_Repository::save_report($report);

        WC_Multi_Store_Logger::write(sprintf(
            'Weekly verification completed: %d products checked, %d discrepancies found in %.2f seconds',
            $report['products_checked'],
            $report['discrepancies_found'],
            $report['duration_seconds']
        ));

        // Send email notification if enabled
        if ($settings['email_enabled'] && $report['discrepancies_found'] > 0) {
            WC_Multi_Store_Weekly_Verification_Email_Notifier::send_email_notification($report);
        }

        // Auto-correct if enabled
        if ($settings['auto_correct'] && $report['discrepancies_found'] > 0) {
            self::auto_correct_discrepancies($report);
        }

        return $report;
        } finally {
            self::release_verification_lock();
        }
    }

    /** Release both the atomic lock and its backwards-compatible transient. */
    private static function release_verification_lock(): void {
        delete_option(self::VERIFICATION_LOCK_OPTION);
        delete_transient(self::VERIFICATION_LOCK);
    }

    /**
     * Whether a fresh sync/async run currently holds the shared lock.
     * A stale lock (> 1 hour, e.g. after a crash) reads as not held so a new
     * run can reclaim it.
     */
    private static function is_verification_lock_held(): bool {
        $lock_data = get_option(self::VERIFICATION_LOCK_OPTION, 0);
        if (!$lock_data) {
            $lock_data = get_transient(self::VERIFICATION_LOCK);
        }
        if (!$lock_data) {
            return false;
        }
        $lock_time = is_numeric($lock_data) ? (int) $lock_data : 0;
        $time_running = $lock_time > 0 ? (time() - $lock_time) : HOUR_IN_SECONDS + 1;
        return $time_running <= HOUR_IN_SECONDS;
    }

    /**
     * Atomically take the shared lock (the same one run_verification() takes).
     * add_option() is a single INSERT against a unique key, so only one of two
     * concurrent requests can win. If a stale lock (> 1 hour) exists, it is
     * atomically reclaimed. Returns false when another run holds an active lock.
     */
    private static function acquire_verification_lock(): bool {
        $now = time();

        $lock_data = get_option(self::VERIFICATION_LOCK_OPTION, 0);
        if (!$lock_data) {
            $lock_data = get_transient(self::VERIFICATION_LOCK);
        }

        if ($lock_data) {
            $lock_time = is_numeric($lock_data) ? (int) $lock_data : 0;
            $time_running = $lock_time > 0 ? ($now - $lock_time) : HOUR_IN_SECONDS + 1;

            if ($time_running > HOUR_IN_SECONDS) {
                WC_Multi_Store_Logger::write(sprintf(
                    'Clearing stale verification lock (running for %d minutes)',
                    round($time_running / 60)
                ), 'warning');
                self::release_verification_lock();
            } else {
                return false;
            }
        }

        if (!add_option(self::VERIFICATION_LOCK_OPTION, $now, '', false)) {
            return false;
        }

        set_transient(self::VERIFICATION_LOCK, $now, 2 * HOUR_IN_SECONDS);
        return true;
    }

    /**
     * Auto-correct discrepancies found in report
     * Limited to prevent queue overflow
     *
     * @param array $report Verification report
     * @return int Number of products queued for correction
     */
    private static function auto_correct_discrepancies(array $report): int {
        $queued = 0;

        if (empty($report['details'])) {
            return 0;
        }

        // Get limit from settings (default: 500 products max)
        $settings = self::get_settings();
        $max_auto_correct = (int) ($settings['auto_correct_limit'] ?? 500);

        // If limit is 0, no limit (but log a warning)
        if ($max_auto_correct === 0) {
            $max_auto_correct = PHP_INT_MAX;
            WC_Multi_Store_Logger::write('Auto-correct limit is 0 (unlimited) - this may cause queue overflow', 'warning');
        }

        // Determine sync type override based on weekly settings
        $sync_type_override = null;
        $weekly_sync_type = $settings['weekly_sync_type'] ?? 'use_default';
        if ($weekly_sync_type !== 'use_default') {
            $sync_type_override = $weekly_sync_type;
        }

        $skipped = 0;
        $unqueued = 0;

        foreach ($report['details'] as $product_report) {
            if (!empty($product_report['discrepancies'])) {
                // Ghost products (product_id = null) exist only on remote — they can't be
                // corrected by re-syncing a local product; skip them here.
                if (empty($product_report['product_id'])) {
                    continue;
                }

                // Check limit
                if ($queued >= $max_auto_correct) {
                    $skipped++;
                    continue;
                }

                // Queue product for sync with high priority
                // Parameters: product_id, trigger, priority, sync_type_override
                $items_added = WC_MSS()->queue_manager->add_product(
                    $product_report['product_id'],
                    'weekly_verification_correction',
                    1, // Highest priority
                    $sync_type_override
                );
                if ($items_added === 0) {
                    $unqueued++;
                    continue;
                }

                // The queue count is per store. Count each product with at least one entry once.
                $queued++;
            }
        }

        if ($unqueued > 0) {
            WC_Multi_Store_Logger::write(sprintf(
                'Auto-correction: %d products produced no queue entries',
                $unqueued
            ), 'warning');
        }

        if ($skipped > 0) {
            WC_Multi_Store_Logger::write(sprintf(
                'Auto-correction: %d products queued, %d skipped (limit: %d, sync_type: %s)',
                $queued,
                $skipped,
                $max_auto_correct,
                $sync_type_override ?: 'default'
            ), 'warning');
        } else {
            WC_Multi_Store_Logger::write(sprintf(
                'Auto-correction: %d products queued for sync (sync_type: %s)',
                $queued,
                $sync_type_override ?: 'default'
            ));
        }

        return $queued;
    }

    /**
     * Get verification settings
     *
     * @return array Settings
     */
    public static function get_settings(): array {
        $defaults = [
            'enabled' => false,
            'schedule' => 'weekly',
            'day_of_week' => 1, // Monday
            'time_of_day' => '02:00',
            'check_stock' => true,
            'check_prices' => true,
            'product_limit' => 0, // 0 = all products
            'batch_size' => 20, // Products per batch
            'sample_mode' => 'all', // all, recent, random, modified
            'auto_correct' => false,
            'email_enabled' => false,
            'email_recipients' => get_option('admin_email'),
        ];

        $settings = get_option('wc_multi_store_sync_weekly_verification', []);
        $merged = wp_parse_args($settings, $defaults);

        // Derive field-check flags from main sync settings
        $sync_settings = WC_Multi_Store_Settings::get_settings();
        $merged['check_categories'] = ($sync_settings['sync_type_default'] === 'full_product');
        $merged['check_full_product'] = ($sync_settings['sync_type_default'] === 'full_product');

        // Primary-wins mode: whatever verification finds is corrected from the primary.
        if (!empty($sync_settings['primary_authoritative'])) {
            $merged['auto_correct'] = true;
        }

        return $merged;
    }

    /**
     * Update verification settings
     *
     * @param array $settings Settings to update
     * @return bool Success
     */
    public static function update_settings(array $settings): bool {
        $current = self::get_settings();
        $updated = array_merge($current, $settings);

        return update_option('wc_multi_store_sync_weekly_verification', $updated);
    }

    /**
     * Schedule the weekly verification
     *
     * @return void
     */
    public static function schedule_verification(): void {
        $settings = self::get_settings();

        if (!$settings['enabled']) {
            self::unschedule_verification();
            return;
        }

        // Calculate next run time based on settings
        $next_run = self::calculate_next_run_time($settings);

        // Unschedule existing action
        as_unschedule_all_actions('wc_multi_store_weekly_verification', [], 'wc_multi_store_sync');

        // Schedule new recurring action
        as_schedule_recurring_action(
            $next_run,
            WEEK_IN_SECONDS,
            'wc_multi_store_weekly_verification',
            [],
            'wc_multi_store_sync'
        );

        WC_Multi_Store_Logger::write(sprintf(
            'Weekly verification scheduled for %s',
            // wp_date() renders in the site timezone; date() would print UTC.
            wp_date('Y-m-d H:i:s', $next_run)
        ));
    }

    /**
     * Unschedule the weekly verification
     *
     * @return void
     */
    public static function unschedule_verification(): void {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('wc_multi_store_weekly_verification', [], 'wc_multi_store_sync');
        }
        WC_Multi_Store_Logger::write('Weekly verification unscheduled');
    }

    /**
     * Calculate next run time based on settings
     *
     * @param array $settings Verification settings
     * @return int Timestamp
     */
    private static function calculate_next_run_time(array $settings): int {
        $day_of_week = intval($settings['day_of_week'] ?? 1);
        $time_of_day = $settings['time_of_day'] ?? '02:00';
        [$hour, $minute] = array_map('intval', explode(':', $time_of_day));

        // current_datetime() is a DateTimeImmutable in the site timezone;
        // plain 'now' would be UTC (WordPress pins PHP's default timezone),
        // firing the run at the wrong instant for non-UTC sites.
        $now = current_datetime();
        $days_until_target = ($day_of_week - (int) $now->format('w') + 7) % 7;

        $next_occurrence = $now->modify("+{$days_until_target} days")->setTime($hour, $minute, 0);

        // If today is the target day and today's target time has already
        // passed, roll over to next week (matches strtotime("next {day}")'s
        // behavior of always skipping today, even when today is the target day).
        if ($days_until_target === 0 && $next_occurrence <= $now) {
            $next_occurrence = $next_occurrence->modify('+7 days');
        }

        return $next_occurrence->getTimestamp();
    }

    /**
     * Get next scheduled run time
     *
     * @return int|false Timestamp or false if not scheduled
     */
    public static function get_next_scheduled_time(): int|false {
        return as_next_scheduled_action('wc_multi_store_weekly_verification', [], 'wc_multi_store_sync');
    }

    // =========================================================================
    // ASYNC BATCH VERIFICATION (for manual trigger to avoid timeouts)
    // =========================================================================

    /**
     * Get batch size for async verification (uses weekly verification settings)
     *
     * @return int Batch size from settings
     */
    private static function get_async_batch_size(): int {
        $settings = self::get_settings();
        return (int) ($settings['batch_size'] ?? 20);
    }

    /**
     * Schedule async verification (called from admin UI)
     *
     * @return array Result with status
     */
    public static function schedule_async_verification(): array {
        WC_Multi_Store_Logger::write('schedule_async_verification called');

        // Check if verification is already running
        $progress = self::get_verification_progress();
        if ($progress && ($progress['status'] ?? '') === 'running') {
            // Check if it's stale (no activity for more than 30 minutes)
            // Use last_activity if available (more accurate), otherwise fall back to started_at
            $last_activity = $progress['last_activity'] ?? strtotime($progress['started_at'] ?? 'now');
            $time_since_activity = time() - $last_activity;
            $max_stale_time = 30 * MINUTE_IN_SECONDS;

            if ($time_since_activity <= $max_stale_time) {
                // A fresh async run is still working — refuse.
                WC_Multi_Store_Logger::write('Verification already running, aborting');
                return [
                    'success' => false,
                    'message' => __('Verification is already running.', 'multi-store-sync-for-woocommerce'),
                ];
            }
        }

        // A shared lock held by a live sync or async run blocks a new async run too.
        // Refuse BEFORE reclaiming any stale progress below: that "stale" run may
        // belong to the lock holder (each batch refreshes the lock), and clearing it
        // would yank the state out from under a run that is still going.
        if (self::is_verification_lock_held()) {
            WC_Multi_Store_Logger::write('Verification already running, aborting');
            return [
                'success' => false,
                'message' => __('Verification is already running.', 'multi-store-sync-for-woocommerce'),
            ];
        }

        // Check Action Scheduler availability
        if (!function_exists('as_schedule_single_action')) {
            WC_Multi_Store_Logger::write('Action Scheduler not available', 'error');
            return [
                'success' => false,
                'message' => __('Action Scheduler not available.', 'multi-store-sync-for-woocommerce'),
            ];
        }

        $settings = self::get_settings();

        // Use cached active stores
        $active_stores = WC_Multi_Store_Settings::get_active_stores();

        if (empty($active_stores)) {
            WC_Multi_Store_Logger::write('No active stores found for verification', 'warning');
            return [
                'success' => false,
                'message' => __('No active stores found.', 'multi-store-sync-for-woocommerce'),
            ];
        }

        WC_Multi_Store_Logger::write(sprintf('Found %d active stores for verification', count($active_stores)));

        // Get products to verify
        $products = WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher::get_products_to_verify($settings);

        if (empty($products)) {
            WC_Multi_Store_Logger::write('No products found for verification', 'warning');
            return [
                'success' => false,
                'message' => __('No products found to verify.', 'multi-store-sync-for-woocommerce'),
            ];
        }

        WC_Multi_Store_Logger::write(sprintf('Found %d products for verification', count($products)));

        // Get batch size at start time (stays consistent throughout verification)
        $batch_size = self::get_async_batch_size();

        // Initialize progress tracking
        $progress_data = [
            'status' => 'running',
            'run_id' => wp_generate_uuid4(),
            'started_at' => current_time('mysql'),
            'last_activity' => time(),
            'total_products' => count($products),
            'processed_products' => 0,
            'current_batch' => 0,
            'batch_size' => $batch_size,
            'total_batches' => ceil(count($products) / $batch_size),
            'discrepancies_found' => 0,
            'missing_products' => 0,
            'orphan_products' => 0,
            'stock_mismatches' => 0,
            'price_mismatches' => 0,
            'category_mismatches' => 0,
            'field_mismatches' => 0,
            'stores_checked' => count($active_stores),
            'details' => [],
        ];

        // Take the shared lock so run_verification() and this async run can never
        // audit the catalog at the same time. Atomic: only one caller wins.
        if (!self::acquire_verification_lock()) {
            WC_Multi_Store_Logger::write('Verification already running, aborting');
            return [
                'success' => false,
                'message' => __('Verification is already running.', 'multi-store-sync-for-woocommerce'),
            ];
        }

        try {
            // Reclaim stale progress under the new lock before scheduling this run.
            if ($progress && ($progress['status'] ?? '') === 'running') {
                // Stale verification detected, clear it
                $last_activity = $progress['last_activity'] ?? strtotime($progress['started_at'] ?? 'now');
                WC_Multi_Store_Logger::write(sprintf(
                    'Clearing stale async verification (no activity for %d minutes, processed %d/%d products)',
                    round((time() - $last_activity) / 60),
                    $progress['processed_products'] ?? 0,
                    $progress['total_products'] ?? 0
                ), 'warning');
                delete_transient(self::ASYNC_PROGRESS_TRANSIENT);

                // Also cancel any pending batch actions
                if (function_exists('as_unschedule_all_actions')) {
                    as_unschedule_all_actions(self::ASYNC_BATCH_HOOK, null, 'wc_multi_store_sync');
                }
            }

            // The product IDs live in their own option (written once) so the
            // per-batch progress updates below stay small.
            update_option(self::ASYNC_PRODUCTS_OPTION, $products, false);

            set_transient(self::ASYNC_PROGRESS_TRANSIENT, $progress_data, HOUR_IN_SECONDS);

            $action_id = self::schedule_async_batch(0, $progress_data);
        } catch (\Throwable $e) {
            self::discard_async_start();
            throw $e;
        }

        if ($action_id === 0) {
            self::discard_async_start();
            return [
                'success' => false,
                'message' => __('Could not schedule verification. Please try again.', 'multi-store-sync-for-woocommerce'),
            ];
        }

        WC_Multi_Store_Logger::write(sprintf(
            'Async verification scheduled: %d products in %d batches (batch size: %d, first action: %d)',
            count($products),
            $progress_data['total_batches'],
            $batch_size,
            $action_id
        ));

        return [
            'success' => true,
            'message' => sprintf(
                /* translators: 1: number of products, 2: number of batches. */
                __('Verification started: %1$d products will be checked in %2$d batches.', 'multi-store-sync-for-woocommerce'),
                count($products),
                $progress_data['total_batches']
            ),
            'total_products' => count($products),
            'total_batches' => $progress_data['total_batches'],
        ];
    }

    private static function discard_async_start(): void {
        delete_option(self::ASYNC_PRODUCTS_OPTION);
        delete_transient(self::ASYNC_PROGRESS_TRANSIENT);
        self::release_verification_lock();
    }

    private static function schedule_async_batch(int $batch_number, array $progress): int {
        // Legacy scheduled runs carried only the batch number.
        $args = isset($progress['run_id']) ? [$batch_number, $progress['run_id']] : [$batch_number];
        try {
            $action_id = as_schedule_single_action(time(), self::ASYNC_BATCH_HOOK, $args, 'wc_multi_store_sync');
        } catch (\Throwable $e) {
            WC_Multi_Store_Logger::write(sprintf('Could not schedule async verification batch %d: %s', $batch_number, $e->getMessage()), 'error');
            return 0;
        }

        if (!$action_id) {
            WC_Multi_Store_Logger::write(sprintf('Could not schedule async verification batch %d', $batch_number), 'error');
            return 0;
        }

        return $action_id;
    }

    private static function is_current_async_batch(array $progress, int $batch_number, ?string $run_id): bool {
        return ($progress['status'] ?? '') === 'running'
            && ($progress['run_id'] ?? null) === $run_id
            && (!isset($progress['current_batch']) || (int) $progress['current_batch'] === $batch_number);
    }

    /**
     * Process a single batch of verification (called by Action Scheduler)
     *
     * @param int $batch_number Current batch number (0-indexed)
     * @param string|null $run_id Identity carried by newer batch actions.
     */
    public static function process_verification_batch(int $batch_number, ?string $run_id = null): void {
        WC_Multi_Store_Logger::write(sprintf('process_verification_batch called with batch_number: %d', $batch_number));

        $progress = get_transient(self::ASYNC_PROGRESS_TRANSIENT);

        if (!$progress || !self::is_current_async_batch($progress, $batch_number, $run_id)) {
            WC_Multi_Store_Logger::write(sprintf(
                'Async verification batch skipped: no matching active verification (progress: %s, status: %s)',
                $progress ? 'exists' : 'null',
                $progress ? ($progress['status'] ?? 'unknown') : 'N/A'
            ));
            return;
        }

        // Refresh the shared lock so its 1-hour staleness recovery cannot steal a
        // live multi-batch run while the batches are still working.
        if (get_option(self::VERIFICATION_LOCK_OPTION) !== false) {
            update_option(self::VERIFICATION_LOCK_OPTION, time(), false);
        }

        $settings = self::get_settings();

        // Use cached active stores
        $active_stores = WC_Multi_Store_Settings::get_active_stores();

        // Get products for this batch (use stored batch size for consistency)
        $batch_size = (int) ($progress['batch_size'] ?? self::get_async_batch_size());
        $offset = $batch_number * $batch_size;
        // Current runs keep the IDs in their own option (written once at
        // schedule time); fall back to the progress payload so a run that was
        // scheduled by an older plugin version still completes.
        $product_ids = get_option(self::ASYNC_PRODUCTS_OPTION, []);
        if (empty($product_ids) && !empty($progress['product_ids'])) {
            $product_ids = $progress['product_ids'];
            update_option(self::ASYNC_PRODUCTS_OPTION, $product_ids, false);
        }
        $batch_products = array_slice((array) $product_ids, $offset, $batch_size);

        if (empty($batch_products)) {
            // No more products, finalize
            self::finalize_async_verification();
            return;
        }

        WC_Multi_Store_Logger::write(sprintf(
            'Processing verification batch %d/%d (%d products)',
            $batch_number + 1,
            $progress['total_batches'],
            count($batch_products)
        ));

        // Process each product in the batch
        // Note: Cache is updated immediately when fetching remote product data (in get_remote_product)
        foreach ($batch_products as $product_id) {
            $product_report = WC_Multi_Store_Weekly_Verification_Comparator::verify_product($product_id, $active_stores, $settings);

            if ($product_report) {
                $progress['processed_products']++;

                if (!empty($product_report['discrepancies'])) {
                    $progress['discrepancies_found'] += count($product_report['discrepancies']);
                    $progress['details'][] = $product_report;
                    WC_Multi_Store_Weekly_Verification_Comparator::tally_discrepancies_by_type($product_report['discrepancies'], $progress);
                }
            }
        }

        // Discard the batch if the visible progress was cancelled or replaced during remote reads.
        $current_progress = get_transient(self::ASYNC_PROGRESS_TRANSIENT);
        if (!$current_progress || !self::is_current_async_batch($current_progress, $batch_number, $run_id)) {
            return;
        }

        self::advance_async_verification($progress, $batch_number + 1);
    }

    /**
     * Continue an async verification after one batch threw an exception.
     * Advances to the next batch (or finalizes on the last one) instead of
     * abandoning the remaining batches — one poisoned batch must not cancel
     * a whole multi-batch run. The failed batch's products stay unverified.
     *
     * @param int $batch_number Batch number (0-indexed) that failed
     * @param string|null $run_id Identity carried by newer batch actions.
     */
    public static function continue_after_failed_batch(int $batch_number, ?string $run_id = null): void {
        $progress = get_transient(self::ASYNC_PROGRESS_TRANSIENT);

        if (!$progress || !self::is_current_async_batch($progress, $batch_number, $run_id)) {
            return;
        }

        $progress['failed_batches'] = array_values(array_unique([
            ...($progress['failed_batches'] ?? []),
            $batch_number,
        ]));
        if (!empty($progress['product_ids'])) {
            $existing_ids = get_option(self::ASYNC_PRODUCTS_OPTION, []);
            if (empty($existing_ids)) {
                update_option(self::ASYNC_PRODUCTS_OPTION, $progress['product_ids'], false);
            }
        }
        self::advance_async_verification($progress, $batch_number + 1);
    }

    private static function advance_async_verification(array $progress, int $next_batch): void {
        $progress['current_batch'] = $next_batch;
        $progress['last_activity'] = time();
        unset($progress['product_ids']); // Keep the product snapshot out of per-batch writes.
        set_transient(self::ASYNC_PROGRESS_TRANSIENT, $progress, 2 * HOUR_IN_SECONDS);

        $total_batches = (int) ($progress['total_batches'] ?? 0);
        if ($next_batch >= $total_batches) {
            self::finalize_async_verification();
        } elseif (self::schedule_async_batch($next_batch, $progress) === 0) {
            $current_progress = get_transient(self::ASYNC_PROGRESS_TRANSIENT);
            if (!$current_progress || !self::is_current_async_batch($current_progress, $next_batch, $progress['run_id'] ?? null)) {
                return;
            }

            $progress['failed_batches'] = [
                ...($progress['failed_batches'] ?? []),
                ...range($next_batch, $total_batches - 1),
            ];
            self::finalize_async_verification($progress);
        }
    }

    private static function store_terminal_async_progress(array $progress): void {
        if (isset($progress['run_id'])) {
            $current_progress = get_transient(self::ASYNC_PROGRESS_TRANSIENT);
            if (!$current_progress || ($current_progress['run_id'] ?? null) !== $progress['run_id'] || ($current_progress['status'] ?? '') !== 'running') {
                return;
            }
        }

        set_transient(self::ASYNC_PROGRESS_TRANSIENT, $progress, 5 * MINUTE_IN_SECONDS);
        delete_option(self::ASYNC_PRODUCTS_OPTION);
        self::release_verification_lock();
    }

    /**
     * Finalize async verification and save report
     */
    private static function finalize_async_verification(?array $incomplete_progress = null): void {
        $progress = $incomplete_progress ?? get_transient(self::ASYNC_PROGRESS_TRANSIENT);

        if (!$progress) {
            return;
        }

        $progress['status'] = empty($progress['failed_batches']) ? 'completed' : 'partial';
        $progress['completed_at'] = current_time('mysql');
        try {
            self::save_async_verification_report($progress, $incomplete_progress === null);
        } catch (\Throwable $e) {
            $progress['status'] = 'partial';
            WC_Multi_Store_Logger::write(sprintf('Could not finish the verification report: %s', $e->getMessage()), 'error');
        } finally {
            self::store_terminal_async_progress($progress);
        }
    }

    private static function save_async_verification_report(array $progress, bool $scan_ghosts): void {
        $settings = self::get_settings();

        // Ghost product reverse scan (done once at finalization, not per batch)
        $ghost_results = $scan_ghosts
            ? WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher::scan_ghost_products(WC_Multi_Store_Settings::get_active_stores(), $settings)
            : [];
        $ghost_details = [];
        foreach ($ghost_results as $ghost) {
            $ghost_details[] = WC_Multi_Store_Weekly_Verification_Comparator::build_ghost_product_detail($ghost);
        }

        // Create final report
        $report = [
            'started_at' => $progress['started_at'],
            'completed_at' => $progress['completed_at'],
            'products_checked' => $progress['processed_products'],
            'stores_checked' => $progress['stores_checked'],
            'discrepancies_found' => $progress['discrepancies_found'] + count($ghost_results),
            'missing_products' => $progress['missing_products'],
            'orphan_products' => $progress['orphan_products'],
            'ghost_products' => count($ghost_results),
            'stock_mismatches' => $progress['stock_mismatches'],
            'price_mismatches' => $progress['price_mismatches'],
            'category_mismatches' => $progress['category_mismatches'] ?? 0,
            'field_mismatches' => $progress['field_mismatches'] ?? 0,
            'details' => [...$progress['details'], ...$ghost_details],
            'status' => $progress['status'],
            // Batch numbers (0-indexed) whose products stayed unverified; persisted
            // with the report (report_data) so the reports screen and the email can
            // say how much of the catalog a 'partial' run actually covered.
            'failed_batches' => array_values(array_map('intval', (array) ($progress['failed_batches'] ?? []))),
        ];

        // Calculate duration
        $start = strtotime($progress['started_at']);
        $end = strtotime($report['completed_at']);
        $report['duration_seconds'] = $end - $start;

        // Clear API client pool to free memory
        WC_Multi_Store_Weekly_Verification_Remote_Data_Fetcher::clear_api_client_pool();

        if (!WC_Multi_Store_Weekly_Verification_Report_Repository::save_report($report)) {
            throw new \RuntimeException('Could not save the verification report.');
        }

        WC_Multi_Store_Logger::write(sprintf(
            'Async verification %s: %d products checked, %d discrepancies found in %d seconds%s',
            $report['status'],
            $report['products_checked'],
            $report['discrepancies_found'],
            $report['duration_seconds'],
            $report['failed_batches'] === [] ? '' : sprintf(' (%d batch(es) failed: %s)', count($report['failed_batches']), implode(', ', $report['failed_batches']))
        ), $report['status'] === 'partial' ? 'warning' : 'info');

        // Send email notification if enabled
        if ($settings['email_enabled'] && $report['discrepancies_found'] > 0) {
            WC_Multi_Store_Weekly_Verification_Email_Notifier::send_email_notification($report);
        }

        // Auto-correct if enabled. A partial run (batches that threw) is not a
        // trustworthy picture of the catalog — the failure usually means the
        // remote data was unreliable during the run — so automatic re-syncs wait
        // for a complete run; the discrepancies are still in the report and email.
        if ($settings['auto_correct'] && $report['discrepancies_found'] > 0) {
            if ($report['status'] === 'partial') {
                WC_Multi_Store_Logger::write(
                    'Auto-correct skipped: the verification run was partial; corrections wait for a complete run',
                    'warning'
                );
            } else {
                self::auto_correct_discrepancies($report);
            }
        }
    }

    /**
     * Get current verification progress
     *
     * @return array|null Progress data or null if no verification running
     */
    public static function get_verification_progress(): ?array {
        $progress = get_transient(self::ASYNC_PROGRESS_TRANSIENT);
        return $progress ?: null;
    }

    /**
     * Cancel running async verification
     *
     * @return bool Success
     */
    public static function cancel_async_verification(): bool {
        $progress = get_transient(self::ASYNC_PROGRESS_TRANSIENT);

        if (!$progress || $progress['status'] !== 'running') {
            return false;
        }

        // Cancel pending batch actions
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::ASYNC_BATCH_HOOK, null, 'wc_multi_store_sync');
        }

        // Update progress to cancelled
        $progress['status'] = 'cancelled';
        $progress['cancelled_at'] = current_time('mysql');
        self::store_terminal_async_progress($progress);

        WC_Multi_Store_Logger::write('Async verification cancelled by user');

        return true;
    }
}
