<?php
/**
 * Admin side of stock approvals: settings, the section and its count,
 * the Approve/Reject actions, the page and the dashboard row.
 */

use Brain\Monkey\Functions;

class StockApprovalAdminTest extends WC_Multi_Store_TestCase
{
    use WC_Multi_Store_Captures_Output;

    private array $options = [];
    private ?array $savedWebhookSettings = null;
    private string $pendingCount = '0';

    protected function setUp(): void
    {
        parent::setUp();
        require_once WC_MSS_PLUGIN_DIR . 'includes/admin-list-table.php';
        if (!defined('WC_MSS_PLUGIN_URL')) {
            define('WC_MSS_PLUGIN_URL', 'http://example.com/wp-content/plugins/wc-multi-store-sync/');
        }
        $this->options = [];
        $this->savedWebhookSettings = null;
        $this->pendingCount = '0';

        Functions\when('add_action')->justReturn(true);
        Functions\when('add_filter')->justReturn(true);
        Functions\when('get_option')->alias(fn($key, $default = false) => $this->options[$key] ?? $default);
        Functions\when('update_option')->alias(function ($key, $value) {
            if ($key === 'wc_multi_store_sync_webhook_settings') {
                $this->savedWebhookSettings = $value;
            }
            $this->options[$key] = $value;
            return true;
        });
        Functions\when('esc_html')->alias(static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'));
        Functions\when('esc_html_e')->alias(static function ($v) {
            echo htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test stub.
        });
        Functions\when('esc_attr_e')->alias(static function ($v) {
            echo htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test stub.
        });
        Functions\when('esc_url')->alias(static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'));
        Functions\when('admin_url')->alias(static fn($p = '') => 'https://main.example/wp-admin/' . $p);
        Functions\when('add_query_arg')->alias(static fn($k, $v, $url) => $url . '&' . $k . '=' . $v);
        Functions\when('wp_kses_post')->alias(static fn($v) => $v);
        Functions\when('wp_nonce_field')->alias(static function ($action) {
            echo '<input type="hidden" name="_wpnonce" data-action="' . htmlspecialchars($action) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test stub.
        });
        Functions\when('get_date_from_gmt')->alias(static fn($d, $f) => 'local:' . $d);
        Functions\when('wp_parse_url')->alias(static fn($u, $c = -1) => parse_url($u, $c));
        Functions\when('get_edit_post_link')->alias(static fn($id) => 'https://main.example/edit/' . $id);
        Functions\when('absint')->alias(static fn($v) => abs((int) $v));
        Functions\when('_n')->alias(static fn($s, $p, $n) => $n === 1 ? $s : $p);

        $test = $this;
        global $wpdb;
        $wpdb = new class ($test) extends wpdb {
            public function __construct(private object $test)
            {
            }
            public function get_var(string $query): mixed
            {
                return $this->test->pendingCount();
            }
        };
        WC_Multi_Store_Settings::clear_static_cache();
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        WC_Multi_Store_Sync::reset_instance();
        parent::tearDown();
    }

    public function pendingCount(): string
    {
        return $this->pendingCount;
    }

    private function integration(): WC_Settings_Page
    {
        if (!class_exists('WC_Multi_Store_Settings_Integration', false)) {
            $content = file_get_contents(WC_MSS_PLUGIN_DIR . 'includes/wc-settings-integration.php');
            $content = preg_replace('/return new WC_Multi_Store_Settings_Integration\(\);/', '', $content);
            $content = preg_replace('/<\?php/', '', $content, 1);
            $content = preg_replace('/if \(!defined\(\'ABSPATH\'\)\) \{\s*exit;\s*\}/', '', $content);
            eval($content);
        }
        return new WC_Multi_Store_Settings_Integration();
    }

    // ── settings ───────────────────────────────────────────────────────────

    private function saveSettings(array $post): array
    {
        $_POST = $post + ['sync_type_default' => 'full_product', 'auth_method' => 'basic_auth', 'match_products_by' => 'sku', 'deletion_mode' => 'trash', 'webhook_secret' => ''];
        Functions\when('check_admin_referer')->justReturn(true);
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('wp_cache_delete')->justReturn(true);
        Functions\when('sanitize_url')->alias(fn($v) => $v);

        $integration = $this->integration();
        \Closure::bind(fn() => $this->handle_save_settings(), $integration, $integration::class)();

        $this->assertNotNull($this->savedWebhookSettings);
        return $this->savedWebhookSettings;
    }

    public function test_settings_save_both_modes_and_the_return_statuses(): void
    {
        $saved = $this->saveSettings([
            'deduction_mode' => 'auto',
            'restock_mode' => 'off',
            'restock_statuses' => ['cancelled', 'failed', 'processing', ['x']],
        ]);

        $this->assertSame('auto', $saved['deduction_mode']);
        $this->assertSame('off', $saved['restock_mode']);
        $this->assertSame(['cancelled', 'failed'], $saved['restock_statuses']);
    }

    public function test_unknown_modes_fall_back_to_the_safe_defaults(): void
    {
        $saved = $this->saveSettings(['deduction_mode' => 'sometimes', 'restock_mode' => 'auto']);

        $this->assertSame('manual', $saved['deduction_mode']);
        $this->assertSame('manual', $saved['restock_mode'], 'returns cannot be made automatic');
        $this->assertSame([], $saved['restock_statuses'], 'no box ticked means no status returns stock');
    }

    public function test_new_settings_wait_for_approval(): void
    {
        $saved = $this->saveSettings([]);

        $this->assertSame('manual', $saved['deduction_mode']);
        $this->assertSame('manual', $saved['restock_mode']);
    }

    public function test_the_approval_email_is_saved_with_the_other_notifications(): void
    {
        $this->saveSettings(['email_notifications_enabled' => '1', 'email_stock_approval_enabled' => '1']);
        $this->assertTrue($this->options['wc_multi_store_sync_email_settings']['stock_approval_enabled']);

        $this->saveSettings(['email_notifications_enabled' => '1']);
        $this->assertFalse($this->options['wc_multi_store_sync_email_settings']['stock_approval_enabled']);
    }

    // ── section ────────────────────────────────────────────────────────────

    public function test_section_is_shown_with_the_waiting_count_when_webhooks_are_on(): void
    {
        $this->options['wc_multi_store_sync_webhook_settings'] = ['enabled' => true];
        $this->pendingCount = '3';

        $sections = $this->integration()->get_sections();

        $this->assertSame('Stock Approvals (3)', $sections['stock-approvals']);
    }

    public function test_section_has_no_count_when_nothing_waits(): void
    {
        $this->options['wc_multi_store_sync_webhook_settings'] = ['enabled' => true];

        $this->assertSame('Stock Approvals', $this->integration()->get_sections()['stock-approvals']);
    }

    public function test_section_is_hidden_while_webhooks_are_off(): void
    {
        $this->assertArrayNotHasKey('stock-approvals', $this->integration()->get_sections());
    }

    // ── actions ────────────────────────────────────────────────────────────

    public function test_approve_and_reject_are_the_actions(): void
    {
        $this->assertSame(['approve' => 'Approve', 'reject' => 'Reject'], WC_Multi_Store_Admin_List_Table::actions_for('stock-approvals'));
    }

    public function test_actions_go_to_the_receiver_with_the_current_user(): void
    {
        Functions\when('get_current_user_id')->justReturn(12);
        $receiver = Mockery::mock(WC_Multi_Store_Webhook_Receiver::class);
        $receiver->shouldReceive('approve')->once()->with(5, 12)->andReturn(true);
        $receiver->shouldReceive('reject')->once()->with(6, 12)->andReturn(new WP_Error('approval_not_pending', 'Already handled'));
        WC_MSS()->webhook_receiver = $receiver;

        $this->assertTrue(WC_Multi_Store_Admin_List_Table::process_item('stock-approvals', 'approve', 5));
        $this->assertSame('approval_not_pending', WC_Multi_Store_Admin_List_Table::process_item('stock-approvals', 'reject', 6)->get_error_code());
        $this->assertFalse(WC_Multi_Store_Admin_List_Table::process_item('stock-approvals', 'delete', 6));
    }

    public function test_actions_report_a_missing_receiver(): void
    {
        Functions\when('get_current_user_id')->justReturn(1);
        WC_MSS()->webhook_receiver = null;

        $this->assertSame('receiver_unavailable', WC_Multi_Store_Admin_List_Table::process_item('stock-approvals', 'approve', 5)->get_error_code());
    }

    // ── page ───────────────────────────────────────────────────────────────

    /**
     * @return array{0: string, 1: ?callable}
     */
    private function renderPage(array $rows, array $webhook_settings = []): array
    {
        $approvals = new WC_MSS_Test_Memory_Stock_Approvals();
        foreach ($rows as $row) {
            $approvals->rows[$row['id']] = $row;
        }
        $render_row = null;
        $html = $this->capture(function () use ($approvals, $webhook_settings, &$render_row) {
            include WC_MSS_PLUGIN_DIR . 'admin/views/stock-approvals.php';
        });
        return [$html, $render_row];
    }

    private function row(array $overrides = []): array
    {
        return array_merge([
            'id' => 1, 'store_url' => 'https://child.example.com', 'remote_order_id' => 55, 'action' => 'deduct',
            'status' => 'pending', 'order_status' => 'processing', 'note' => '', 'message' => '',
            'created_at' => '2026-12-24 08:00:00',
            'lines' => [['product_id' => 10, 'sku' => 'A<1>', 'quantity' => 3, 'name' => 'Shirt']],
        ], $overrides);
    }

    public function test_page_shows_the_modes_and_the_waiting_filter(): void
    {
        [$html] = $this->renderPage([$this->row()], ['deduction_mode' => 'manual']);

        $this->assertStringContainsString('New orders: <strong>waits for approval</strong>. Cancelled and refunded orders: <strong>waits for approval</strong>.', $html);
        $this->assertStringContainsString('class="current" aria-current="page">Waiting for approval <span class="count">(1)</span>', $html);
        $this->assertStringContainsString('data-action="bulk-wc-mss-stock-approvals"', $html);
    }

    public function test_page_says_when_nothing_waits(): void
    {
        [$html, $render] = $this->renderPage([$this->row(['status' => 'applied'])]);

        $this->assertStringContainsString('Nothing is waiting for approval.', $html);
        $this->assertNull($render);
    }

    public function test_waiting_rows_have_approve_and_reject_buttons(): void
    {
        [, $render] = $this->renderPage([$this->row()]);

        $html = $this->capture(fn() => $render($this->row(['note' => 'Check <quantities>'])));

        $this->assertStringContainsString('value="approve:1"', $html);
        $this->assertStringContainsString('value="reject:1"', $html);
        $this->assertStringContainsString('Deduct from stock (−)', $html);
        $this->assertStringContainsString('<code>A&lt;1&gt;</code>', $html);
        $this->assertStringContainsString('&times; 3', $html);
        $this->assertStringContainsString('https://main.example/edit/10', $html);
        $this->assertStringContainsString('Check &lt;quantities&gt;', $html);
        $this->assertStringContainsString('#55', $html);
        $this->assertStringContainsString('child.example.com', $html);
    }

    public function test_decided_rows_have_no_buttons_and_show_the_outcome(): void
    {
        [, $render] = $this->renderPage([$this->row()]);

        $html = $this->capture(fn() => $render($this->row([
            'action' => 'restock', 'status' => 'applied', 'message' => 'Returned stock for 1 product.',
            'lines' => [['product_id' => 0, 'sku' => 'GONE', 'quantity' => 2]],
        ])));

        $this->assertStringNotContainsString('approve:', $html);
        $this->assertStringContainsString('Return to stock (+)', $html);
        $this->assertStringContainsString('Applied', $html);
        $this->assertStringContainsString('Returned stock for 1 product.', $html);
        $this->assertStringContainsString('not found in the main store', $html);
    }

    public function test_failed_rows_can_be_tried_again(): void
    {
        [, $render] = $this->renderPage([$this->row()]);

        $this->assertStringContainsString('value="approve:4"', $this->capture(fn() => $render($this->row(['id' => 4, 'status' => 'failed']))));
    }

    public function test_an_unknown_status_filter_shows_the_waiting_rows(): void
    {
        $_GET['status'] = 'nonsense';

        [$html] = $this->renderPage([$this->row()]);

        $this->assertStringContainsString('class="current" aria-current="page">Waiting for approval', $html);
    }

    public function test_partial_refunds_are_named_in_the_change(): void
    {
        [, $render] = $this->renderPage([$this->row()]);

        $html = $this->capture(fn() => $render($this->row(['action' => 'restock', 'refund_id' => 71])));

        $this->assertStringContainsString('Partial refund #71', $html);
        $this->assertStringNotContainsString('Partial refund', $this->capture(fn() => $render($this->row(['action' => 'restock', 'refund_id' => 0]))));
    }

    public function test_order_edits_are_named_in_the_change(): void
    {
        [, $render] = $this->renderPage([$this->row()]);

        $more = $this->capture(fn() => $render($this->row(['action' => 'edit_deduct', 'refund_id' => 1])));
        $less = $this->capture(fn() => $render($this->row(['action' => 'edit_restock', 'refund_id' => 2])));

        $this->assertStringContainsString('Deduct from stock (−)', $more);
        $this->assertStringContainsString('Order edited', $more);
        $this->assertStringNotContainsString('Partial refund', $more);
        $this->assertStringContainsString('Return to stock (+)', $less);
        $this->assertStringContainsString('Order edited', $less);
    }

    public function test_page_warns_about_stores_whose_order_webhook_is_broken(): void
    {
        $this->options['wc_multi_store_sync_stores'] = [
            'https://broken.example' => ['status' => 'active', 'health_status' => ['checks' => ['order_webhook' => ['status' => 'warning', 'message' => 'WooCommerce disabled <it>']]]],
            'https://fine.example' => ['status' => 'active', 'health_status' => ['checks' => ['order_webhook' => ['status' => 'pass', 'message' => 'Order webhook active']]]],
            'https://unchecked.example' => ['status' => 'active'],
        ];
        WC_Multi_Store_Settings::clear_static_cache();

        [$html] = $this->renderPage([]);

        $this->assertStringContainsString('<strong>https://broken.example</strong> WooCommerce disabled &lt;it&gt;', $html);
        $this->assertStringNotContainsString('fine.example', $html);
        $this->assertStringNotContainsString('unchecked.example', $html);
        WC_Multi_Store_Settings::clear_static_cache();
    }

    // ── webhook log ────────────────────────────────────────────────────────

    public function test_new_webhook_log_types_have_labels(): void
    {
        $this->assertSame('Waiting for approval', WC_Multi_Store_Webhook_Log_Type::APPROVAL_PENDING->label());
        $this->assertSame('Stock returned', WC_Multi_Store_Webhook_Log_Type::STOCK_RESTORED->label());
    }
}
