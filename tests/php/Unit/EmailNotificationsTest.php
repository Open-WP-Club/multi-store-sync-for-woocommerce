<?php
/**
 * Unit tests for WC_Multi_Store_Email_Notifications
 */

use Brain\Monkey;
use Brain\Monkey\Functions;

class EmailNotificationsTest extends WC_Multi_Store_TestCase
{
    /** @var list<array{to: mixed, subject: mixed}> Emails passed to wp_mail(). */
    private array $mails = [];

    /** Record outgoing mail instead of sending it. */
    private function captureMail(): void
    {
        $this->mails = [];
        Functions\when('wp_mail')->alias(function ($to, $subject = '') {
            $this->mails[] = ['to' => $to, 'subject' => $subject];
            return true;
        });
    }

    /** @param array<string, mixed> $email  wc_multi_store_sync_email_settings override */
    private function stubEmailSettings(array $email, ?array $conflict = null): void
    {
        Functions\when('get_option')->alias(function ($option, $default = false) use ($email, $conflict) {
            if ($option === 'admin_email') return 'admin@example.com';
            if ($option === 'wc_multi_store_sync_email_settings') return $email;
            if ($option === 'wc_mss_conflict_settings' && $conflict !== null) return $conflict;
            return $default;
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpEmailMocks();
    }

    protected function setUpEmailMocks(): void
    {
        Functions\when('add_action')->justReturn(true);
        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'admin_email') {
                return 'admin@example.com';
            }
            if ($option === 'wc_multi_store_sync_email_settings') {
                return [];
            }
            return $default;
        });
        Functions\when('update_option')->justReturn(true);
        Functions\when('current_time')->justReturn('2024-01-15 12:00:00');
        Functions\when('get_bloginfo')->justReturn('Test Store');
        Functions\when('wp_mail')->justReturn(true);
        Functions\when('do_action')->justReturn(null);
        Functions\when('esc_html')->alias(fn($text) => htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'));
        Functions\when('get_transient')->justReturn(false);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('admin_url')->alias(fn($path = '') => 'https://example.com/wp-admin/' . ltrim((string)$path, '/'));
        Functions\when('esc_url')->alias(fn($url) => $url);
    }

    public function test_class_exists(): void
    {
        $this->assertTrue(class_exists('WC_Multi_Store_Email_Notifications'));
    }

    public function test_get_settings_defaults(): void
    {
        $settings = WC_Multi_Store_Email_Notifications::get_settings();

        $this->assertFalse($settings['enabled']);
        $this->assertEquals('admin@example.com', $settings['recipient_email']);
        $this->assertTrue($settings['failed_sync_enabled']);
        $this->assertFalse($settings['daily_summary_enabled']);
        $this->assertFalse($settings['low_stock_enabled']);
        $this->assertEquals(10, $settings['low_stock_threshold']);
        $this->assertTrue($settings['api_error_enabled']);
        $this->assertEquals('08:00', $settings['daily_summary_time']);
    }

    public function test_get_settings_merges_stored_values(): void
    {
        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'admin_email') return 'admin@example.com';
            if ($option === 'wc_multi_store_sync_email_settings') {
                return [
                    'enabled' => true,
                    'recipient_email' => 'custom@example.com',
                    'low_stock_threshold' => 5,
                ];
            }
            return $default;
        });

        $settings = WC_Multi_Store_Email_Notifications::get_settings();

        $this->assertTrue($settings['enabled']);
        $this->assertEquals('custom@example.com', $settings['recipient_email']);
        $this->assertEquals(5, $settings['low_stock_threshold']);
        // Defaults should still be present for unset keys
        $this->assertTrue($settings['failed_sync_enabled']);
    }

    public function test_update_settings(): void
    {
        $saved = [];
        Functions\when('update_option')->alias(function ($option, $value) use (&$saved) {
            $saved[$option] = $value;
            return true;
        });

        $result = WC_Multi_Store_Email_Notifications::update_settings([
            'enabled' => true,
            'recipient_email' => 'new@example.com',
        ]);

        $this->assertTrue($result);
        $this->assertArrayHasKey('wc_multi_store_sync_email_settings', $saved);
        $this->assertTrue($saved['wc_multi_store_sync_email_settings']['enabled']);
        $this->assertSame('new@example.com', $saved['wc_multi_store_sync_email_settings']['recipient_email']);
    }

    public function test_is_enabled_false_by_default(): void
    {
        $this->assertFalse(WC_Multi_Store_Email_Notifications::is_enabled());
    }

    public function test_is_enabled_true_when_set(): void
    {
        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'admin_email') return 'admin@example.com';
            if ($option === 'wc_multi_store_sync_email_settings') {
                return ['enabled' => true];
            }
            return $default;
        });

        $this->assertTrue(WC_Multi_Store_Email_Notifications::is_enabled());
    }

    public function test_notification_handlers_read_email_settings_once(): void
    {
        $reads = 0;
        Functions\when('get_option')->alias(function ($option, $default = false) use (&$reads) {
            if ($option === 'wc_multi_store_sync_email_settings') {
                $reads++;
                return ['enabled' => false];
            }
            return $option === 'admin_email' ? 'admin@example.com' : $default;
        });
        $notifier = new WC_Multi_Store_Email_Notifications();
        $notifier->send_failed_sync_notification(1, 'https://store.test', 'error');
        $notifier->send_api_error_notification('https://store.test', 'error');
        $notifier->send_low_stock_notification(1, 'https://store.test', 0);
        $notifier->send_conflict_notification(1, 2, 'https://store.test', []);
        $notifier->send_daily_summary();

        $this->assertSame(5, $reads);
    }

    public function test_send_failed_sync_notification_disabled(): void
    {
        // Notifications disabled by default: nothing is sent and no daily slot is claimed
        $this->captureMail();
        $slots = 0;
        Functions\when('set_transient')->alias(function () use (&$slots) {
            $slots++;
            return true;
        });
        Functions\expect('wc_get_product')->never();

        $notifier = new WC_Multi_Store_Email_Notifications();
        $notifier->send_failed_sync_notification(1, 'https://store.com', 'Error');

        $this->assertSame([], $this->mails);
        $this->assertSame(0, $slots);
        $this->addToAssertionCount(\Mockery::getContainer()->mockery_getExpectationCount());
    }

    public function test_send_failed_sync_notification_product_not_found(): void
    {
        $this->stubEmailSettings(['enabled' => true, 'failed_sync_enabled' => true]);
        $this->captureMail();
        Functions\expect('wc_get_product')->once()->with(999)->andReturn(false);

        $notifier = new WC_Multi_Store_Email_Notifications();
        $notifier->send_failed_sync_notification(999, 'https://store.com', 'Error');

        $this->assertSame([], $this->mails, 'A deleted product must not produce an email');
        $this->addToAssertionCount(\Mockery::getContainer()->mockery_getExpectationCount());
    }

    public function test_send_failed_sync_notification_sends_email(): void
    {
        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'admin_email') return 'admin@example.com';
            if ($option === 'wc_multi_store_sync_email_settings') {
                return [
                    'enabled' => true,
                    'failed_sync_enabled' => true,
                    'recipient_email' => 'admin@example.com',
                ];
            }
            return $default;
        });

        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('get_name')->andReturn('Test Product');
        $product->shouldReceive('get_sku')->andReturn('SKU-001');
        Functions\when('wc_get_product')->justReturn($product);

        $emailSent = false;
        Functions\when('wp_mail')->alias(function ($to, $subject, $message) use (&$emailSent) {
            $emailSent = true;
            $this->assertEquals('admin@example.com', $to);
            $this->assertStringContainsString('Sync Failed', $subject);
            $this->assertStringContainsString('Test Product', $message);
            return true;
        });

        $notifier = new WC_Multi_Store_Email_Notifications();
        $notifier->send_failed_sync_notification(1, 'https://store.com', 'API timeout');
        $this->assertTrue($emailSent);
    }

    public function test_send_api_error_notification_disabled(): void
    {
        $this->captureMail();

        $notifier = new WC_Multi_Store_Email_Notifications();
        $notifier->send_api_error_notification('https://store.com', 'Connection refused');

        $this->assertSame([], $this->mails);
    }

    public function test_send_api_error_notification_sends_email(): void
    {
        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'admin_email') return 'admin@example.com';
            if ($option === 'wc_multi_store_sync_email_settings') {
                return [
                    'enabled' => true,
                    'api_error_enabled' => true,
                    'recipient_email' => 'admin@example.com',
                ];
            }
            return $default;
        });

        $emailSent = false;
        Functions\when('wp_mail')->alias(function ($to, $subject, $message) use (&$emailSent) {
            $emailSent = true;
            $this->assertStringContainsString('API Error', $subject);
            $this->assertStringContainsString('Connection refused', $message);
            return true;
        });

        $notifier = new WC_Multi_Store_Email_Notifications();
        $notifier->send_api_error_notification('https://store.com', 'Connection refused');
        $this->assertTrue($emailSent);
    }

    public function test_send_low_stock_notification_above_threshold(): void
    {
        $this->stubEmailSettings(['enabled' => true, 'low_stock_enabled' => true, 'low_stock_threshold' => 10]);
        $this->captureMail();
        Functions\expect('wc_get_product')->never();

        // Stock (15) is above threshold (10), should NOT send
        $notifier = new WC_Multi_Store_Email_Notifications();
        $notifier->send_low_stock_notification(1, 'https://store.com', 15);

        $this->assertSame([], $this->mails);
        $this->addToAssertionCount(\Mockery::getContainer()->mockery_getExpectationCount());
    }

    public function test_send_low_stock_notification_below_threshold(): void
    {
        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'admin_email') return 'admin@example.com';
            if ($option === 'wc_multi_store_sync_email_settings') {
                return [
                    'enabled' => true,
                    'low_stock_enabled' => true,
                    'low_stock_threshold' => 10,
                    'recipient_email' => 'admin@example.com',
                ];
            }
            return $default;
        });

        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('get_name')->andReturn('Low Stock Product');
        $product->shouldReceive('get_sku')->andReturn('LSP-001');
        Functions\when('wc_get_product')->justReturn($product);

        $emailSent = false;
        Functions\when('wp_mail')->alias(function ($to, $subject, $message) use (&$emailSent) {
            $emailSent = true;
            $this->assertStringContainsString('Low Stock', $subject);
            $this->assertStringContainsString('Low Stock Product', $message);
            return true;
        });

        $notifier = new WC_Multi_Store_Email_Notifications();
        $notifier->send_low_stock_notification(1, 'https://store.com', 3);
        $this->assertTrue($emailSent);
    }

    public function test_get_default_template_failed_sync(): void
    {
        $notifier = new WC_Multi_Store_Email_Notifications();
        $method = new ReflectionMethod($notifier, 'get_default_template');

        $data = [
            'product_name' => 'Widget',
            'product_sku' => 'WDG-001',
            'product_id' => 42,
            'store_url' => 'https://store.com',
            'error_message' => 'API timeout',
            'timestamp' => '2024-01-15 12:00:00',
        ];

        $html = $method->invoke($notifier, 'failed-sync', $data);

        $this->assertStringContainsString('Product Sync Failed', $html);
        $this->assertStringContainsString('Widget', $html);
        $this->assertStringContainsString('WDG-001', $html);
        $this->assertStringContainsString('API timeout', $html);
    }

    public function test_get_default_template_api_error(): void
    {
        $notifier = new WC_Multi_Store_Email_Notifications();
        $method = new ReflectionMethod($notifier, 'get_default_template');

        $data = [
            'store_url' => 'https://store.com',
            'error_message' => 'Connection refused',
            'timestamp' => '2024-01-15 12:00:00',
        ];

        $html = $method->invoke($notifier, 'api-error', $data);

        $this->assertStringContainsString('API Error Alert', $html);
        $this->assertStringContainsString('Connection refused', $html);
    }

    public function test_get_default_template_low_stock(): void
    {
        $notifier = new WC_Multi_Store_Email_Notifications();
        $method = new ReflectionMethod($notifier, 'get_default_template');

        $data = [
            'product_name' => 'Gadget',
            'product_sku' => 'GDG-001',
            'store_url' => 'https://store.com',
            'stock_quantity' => 3,
            'threshold' => 10,
            'timestamp' => '2024-01-15 12:00:00',
        ];

        $html = $method->invoke($notifier, 'low-stock', $data);

        $this->assertStringContainsString('Low Stock Alert', $html);
        $this->assertStringContainsString('Gadget', $html);
    }

    public function test_get_default_template_conflict_detected(): void
    {
        $notifier = new WC_Multi_Store_Email_Notifications();
        $method = new ReflectionMethod($notifier, 'get_default_template');

        $data = [
            'product_name' => 'Widget',
            'product_sku' => 'WDG-001',
            'store_url' => 'https://store.com',
            'changed_fields' => 'name, regular_price',
            'timestamp' => '2024-01-15 12:00:00',
        ];

        $html = $method->invoke($notifier, 'conflict-detected', $data);

        $this->assertStringContainsString('Sync Conflict Detected', $html);
        $this->assertStringContainsString('Widget', $html);
        $this->assertStringContainsString('name, regular_price', $html);
    }

    public function test_get_default_template_unknown_returns_empty(): void
    {
        $notifier = new WC_Multi_Store_Email_Notifications();
        $method = new ReflectionMethod($notifier, 'get_default_template');

        $html = $method->invoke($notifier, 'nonexistent', []);

        $this->assertEquals('', $html);
    }

    public function test_trigger_sync_failed_calls_do_action(): void
    {
        $called = false;
        Functions\when('do_action')->alias(function ($hook) use (&$called) {
            if ($hook === 'wc_mss_sync_failed') {
                $called = true;
            }
        });

        WC_Multi_Store_Email_Notifications::trigger_sync_failed(42, 'https://store.com', 'Error msg');
        $this->assertTrue($called);
    }

    public function test_trigger_api_error_calls_do_action(): void
    {
        $called = false;
        Functions\when('do_action')->alias(function ($hook) use (&$called) {
            if ($hook === 'wc_mss_api_error') {
                $called = true;
            }
        });

        WC_Multi_Store_Email_Notifications::trigger_api_error('https://store.com', 'API down');
        $this->assertTrue($called);
    }

    public function test_trigger_low_stock_calls_do_action(): void
    {
        $called = false;
        Functions\when('do_action')->alias(function ($hook) use (&$called) {
            if ($hook === 'wc_mss_low_stock_detected') {
                $called = true;
            }
        });

        WC_Multi_Store_Email_Notifications::trigger_low_stock(42, 'https://store.com', 5);
        $this->assertTrue($called);
    }

    public function test_trigger_conflict_detected_calls_do_action(): void
    {
        $triggeredArgs = null;
        Functions\when('do_action')->alias(function ($hook, ...$args) use (&$triggeredArgs) {
            if ($hook === 'wc_mss_conflict_detected') {
                $triggeredArgs = $args;
            }
        });

        WC_Multi_Store_Email_Notifications::trigger_conflict_detected(1, 123, 'https://store.com', ['name']);

        $this->assertSame([1, 123, 'https://store.com', ['name']], $triggeredArgs);
    }

    public function test_send_conflict_notification_disabled(): void
    {
        // Notifications disabled by default, should return without sending
        $this->captureMail();
        Functions\expect('wc_get_product')->never();

        $notifier = new WC_Multi_Store_Email_Notifications();
        $notifier->send_conflict_notification(1, 123, 'https://store.com', ['name']);

        $this->assertSame([], $this->mails);
        $this->addToAssertionCount(\Mockery::getContainer()->mockery_getExpectationCount());
    }

    public function test_send_conflict_notification_notify_email_setting_disabled(): void
    {
        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'admin_email') return 'admin@example.com';
            if ($option === 'wc_multi_store_sync_email_settings') {
                return ['enabled' => true];
            }
            if ($option === 'wc_mss_conflict_settings') {
                return ['notify_email' => false];
            }
            return $default;
        });

        $emailSent = false;
        Functions\when('wp_mail')->alias(function (...$args) use (&$emailSent) {
            $emailSent = true;
            return true;
        });

        $notifier = new WC_Multi_Store_Email_Notifications();
        $notifier->send_conflict_notification(1, 123, 'https://store.com', ['name']);

        $this->assertFalse($emailSent);
    }

    public function test_send_conflict_notification_sends_email(): void
    {
        Functions\when('get_option')->alias(function ($option, $default = false) {
            if ($option === 'admin_email') return 'admin@example.com';
            if ($option === 'wc_multi_store_sync_email_settings') {
                return [
                    'enabled' => true,
                    'recipient_email' => 'admin@example.com',
                ];
            }
            if ($option === 'wc_mss_conflict_settings') {
                return ['notify_email' => true];
            }
            return $default;
        });

        $product = \Mockery::mock('WC_Product');
        $product->shouldReceive('get_name')->andReturn('Test Product');
        $product->shouldReceive('get_sku')->andReturn('SKU-001');
        Functions\when('wc_get_product')->justReturn($product);

        $emailSent = false;
        Functions\when('wp_mail')->alias(function ($to, $subject, $message) use (&$emailSent) {
            $emailSent = true;
            $this->assertEquals('admin@example.com', $to);
            $this->assertStringContainsString('Conflict Detected', $subject);
            $this->assertStringContainsString('Test Product', $message);
            return true;
        });

        $notifier = new WC_Multi_Store_Email_Notifications();
        $notifier->send_conflict_notification(1, 123, 'https://store.com', ['name', 'regular_price']);

        $this->assertTrue($emailSent);
    }

    public function test_send_conflict_notification_product_not_found(): void
    {
        $this->stubEmailSettings(['enabled' => true], ['notify_email' => true]);
        $this->captureMail();
        Functions\expect('wc_get_product')->once()->with(999)->andReturn(false);

        $notifier = new WC_Multi_Store_Email_Notifications();
        $notifier->send_conflict_notification(999, 123, 'https://store.com', ['name']);

        $this->assertSame([], $this->mails);
        $this->addToAssertionCount(\Mockery::getContainer()->mockery_getExpectationCount());
    }
    public function test_daily_summary_uses_the_wordpress_calendar_day_across_dst(): void
    {
        Functions\when('get_option')->alias(static fn($name, $default = false) =>
            $name === 'wc_multi_store_sync_email_settings'
                ? ['enabled' => true, 'daily_summary_enabled' => true, 'recipient_email' => 'admin@example.com']
                : ($name === 'admin_email' ? 'admin@example.com' : $default)
        );
        Functions\when('current_datetime')->justReturn(new DateTimeImmutable('2026-03-30 00:30:00', new DateTimeZone('Europe/Sofia')));
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->twice()->with(\Mockery::type('string'), '2026-03-29', '2026-03-30')->andReturn('SUMMARY');
        $wpdb->shouldReceive('get_row')->once()->with('SUMMARY')->andReturn((object) [
            'total_syncs' => 2, 'successful_syncs' => 1, 'failed_syncs' => 1, 'avg_duration' => 125.5, 'total_api_calls' => 4,
        ]);
        $wpdb->shouldReceive('get_results')->once()->with('SUMMARY', ARRAY_A)->andReturn([]);
        $sent = [];
        Functions\when('wp_mail')->alias(static function ($to, $subject, $message, $headers) use (&$sent): bool {
            $sent[] = compact('to', 'subject', 'message');
            return true;
        });
        (new WC_Multi_Store_Email_Notifications())->send_daily_summary();
        $this->assertCount(1, $sent);
        $this->assertStringContainsString('March 29, 2026', $sent[0]['subject']);
        $this->assertStringContainsString('126', $sent[0]['message']);
    }

    public function test_daily_summary_does_not_send_a_misleading_empty_report_when_database_fails(): void
    {
        Functions\when('get_option')->alias(static fn($name, $default = false) =>
            $name === 'wc_multi_store_sync_email_settings'
                ? ['enabled' => true, 'daily_summary_enabled' => true, 'recipient_email' => 'admin@example.com']
                : ($name === 'admin_email' ? 'admin@example.com' : $default)
        );
        Functions\when('current_datetime')->justReturn(new DateTimeImmutable('2026-03-30 00:30:00', new DateTimeZone('Europe/Sofia')));
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('SUMMARY');
        $wpdb->shouldReceive('get_row')->once()->andReturn(null);
        $wpdb->shouldReceive('get_results')->andReturn([]);
        $sent = false;
        Functions\when('wp_mail')->alias(static function () use (&$sent): bool { $sent = true; return true; });
        (new WC_Multi_Store_Email_Notifications())->send_daily_summary();
        $this->assertFalse($sent);
    }

    public function test_daily_summary_does_not_send_when_store_breakdown_query_fails(): void {
        Functions\when('get_option')->alias(static fn($name, $default = false) =>
            $name === 'wc_multi_store_sync_email_settings'
                ? ['enabled' => true, 'daily_summary_enabled' => true, 'recipient_email' => 'admin@example.com']
                : ($name === 'admin_email' ? 'admin@example.com' : $default)
        );
        Functions\when('current_datetime')->justReturn(new DateTimeImmutable('2026-03-30', new DateTimeZone('Europe/Sofia')));
        global $wpdb;
        $wpdb = \Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('SUMMARY');
        $wpdb->shouldReceive('get_row')->once()->andReturn((object) [
            'total_syncs' => 2, 'successful_syncs' => 1, 'failed_syncs' => 1, 'avg_duration' => 100, 'total_api_calls' => 4,
        ]);
        $wpdb->shouldReceive('get_results')->once()->andReturn(null);
        $sent = false;
        Functions\when('wp_mail')->alias(static function () use (&$sent): bool { $sent = true; return true; });
        (new WC_Multi_Store_Email_Notifications())->send_daily_summary();
        $this->assertFalse($sent);
    }

}
