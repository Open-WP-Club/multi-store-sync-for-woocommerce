<?php
/**
 * Email about stock changes waiting for approval
 */

use Brain\Monkey\Functions;

class StockApprovalEmailTest extends WC_Multi_Store_TestCase
{
    private array $email = [];
    private array $transients = [];
    /** @var list<array{to: mixed, subject: string, body: string}> */
    private array $mails = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->email = ['enabled' => true, 'recipient_email' => 'owner@example.com', 'stock_approval_enabled' => true];
        $this->transients = [];
        $this->mails = [];

        Functions\when('add_action')->justReturn(true);
        Functions\when('get_option')->alias(fn($opt, $default = false) => match ($opt) {
            'admin_email' => 'admin@example.com',
            'wc_multi_store_sync_email_settings' => $this->email,
            'wc_multi_store_sync_webhook_settings' => ['enabled' => true],
            default => $default,
        });
        Functions\when('get_transient')->alias(fn($k) => $this->transients[$k] ?? false);
        Functions\when('set_transient')->alias(function ($k, $v, $ttl) {
            $this->transients[$k] = $ttl;
            return true;
        });
        Functions\when('current_time')->justReturn('2026-12-24 12:00:00');
        Functions\when('get_bloginfo')->justReturn('Main Store');
        Functions\when('admin_url')->alias(fn($path = '') => 'https://main.example/wp-admin/' . $path);
        Functions\when('esc_url')->alias(fn($url) => $url);
        Functions\when('esc_html')->alias(fn($text) => htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'));
        Functions\when('esc_attr')->alias(fn($text) => htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'));
        Functions\when('_n')->alias(fn($single, $plural, $n) => $n === 1 ? $single : $plural);
        Functions\when('wp_mail')->alias(function ($to, $subject, $body) {
            $this->mails[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
            return true;
        });

        global $wpdb;
        $wpdb = new class extends wpdb {
            public function __construct()
            {
            }
            public function prepare(string $query, mixed ...$args): string
            {
                return $query;
            }
            public function get_var(?string $query = null, int $x = 0, int $y = 0): string
            {
                return '4';
            }
        };
        WC_Multi_Store_Settings::clear_static_cache();
    }

    public function test_it_is_off_by_default(): void
    {
        $this->email = ['enabled' => true];
        $this->assertFalse(WC_Multi_Store_Email_Notifications::get_settings()['stock_approval_enabled']);

        (new WC_Multi_Store_Email_Notifications())->send_stock_approval_notification('https://child.example', 500, 'deduct');

        $this->assertSame([], $this->mails);
    }

    public function test_it_needs_email_notifications_on_as_well(): void
    {
        $this->email['enabled'] = false;
        (new WC_Multi_Store_Email_Notifications())->send_stock_approval_notification('https://child.example', 500, 'deduct');

        $this->assertSame([], $this->mails);
    }

    public function test_it_counts_everything_waiting_and_links_to_the_list(): void
    {
        (new WC_Multi_Store_Email_Notifications())->send_stock_approval_notification('https://child.example', 500, 'restock');

        $this->assertCount(1, $this->mails);
        $mail = $this->mails[0];
        $this->assertSame('owner@example.com', $mail['to']);
        $this->assertSame('[Main Store] 4 stock changes wait for your approval', $mail['subject']);
        $this->assertStringContainsString('#500 · https://child.example', $mail['body']);
        $this->assertStringContainsString('Return stock', $mail['body']);
        $this->assertStringContainsString('section=stock-approvals', $mail['body']);
    }

    public function test_a_busy_hour_sends_one_email(): void
    {
        $notifications = new WC_Multi_Store_Email_Notifications();

        $notifications->send_stock_approval_notification('https://child.example', 500, 'deduct');
        $notifications->send_stock_approval_notification('https://child.example', 501, 'deduct');

        $this->assertCount(1, $this->mails);
        $this->assertSame(HOUR_IN_SECONDS, $this->transients['wc_mss_email_sent_stock_approval']);
    }

    public function test_it_listens_for_waiting_stock_changes(): void
    {
        $hooks = [];
        Functions\when('add_action')->alias(function (string $hook, $callback, $priority = 10, $args = 1) use (&$hooks) {
            $hooks[$hook] = $args;
            return true;
        });

        new WC_Multi_Store_Email_Notifications();

        $this->assertSame(3, $hooks['wc_mss_stock_approval_pending']);
    }
}
