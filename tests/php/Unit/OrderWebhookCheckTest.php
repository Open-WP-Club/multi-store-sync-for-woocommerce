<?php
/**
 * Unit tests for WC_Multi_Store_Order_Webhook_Check
 */

use Brain\Monkey\Functions;

class OrderWebhookCheckTest extends WC_Multi_Store_TestCase
{
    private const STORE = 'https://child.example';
    private const EXPECTED = 'https://main.example/wp-json/wc-multi-store-sync/v1/webhook/order?store_url=https%3A%2F%2Fchild.example';

    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('wp_parse_url')->alias(fn($url, $c = -1) => $c === -1 ? parse_url($url) : parse_url($url, $c));
        Functions\when('untrailingslashit')->alias(fn($s) => rtrim((string) $s, '/\\'));
    }

    private function webhook(array $overrides = []): array
    {
        return $overrides + ['id' => 1, 'status' => 'active', 'topic' => 'order.updated', 'delivery_url' => self::EXPECTED];
    }

    private function evaluate(array $webhooks): array
    {
        return WC_Multi_Store_Order_Webhook_Check::evaluate($webhooks, self::STORE, self::EXPECTED);
    }

    public function test_an_active_order_updated_webhook_passes(): void
    {
        $this->assertSame('pass', $this->evaluate([$this->webhook()])['status']);
    }

    public function test_a_store_without_our_webhook_fails(): void
    {
        $result = $this->evaluate([
            $this->webhook(['delivery_url' => 'https://crm.example/hook']),
            $this->webhook(['delivery_url' => 'https://other-main.example/wp-json/wc-multi-store-sync/v1/webhook/order?store_url=https%3A%2F%2Fchild.example']),
            'not a webhook',
            ['delivery_url' => 42],
        ]);

        $this->assertSame('fail', $result['status']);
        $this->assertStringContainsString('No webhook on this store', $result['message']);
        $this->assertSame('fail', $this->evaluate([])['status']);
    }

    public function test_a_disabled_webhook_fails_and_says_how_to_recover(): void
    {
        $result = $this->evaluate([$this->webhook(['status' => 'disabled'])]);

        $this->assertSame('fail', $result['status']);
        $this->assertStringContainsString('disabled', $result['message']);
        $this->assertStringContainsString('Stock Approvals', $result['message']);
    }

    public function test_a_paused_webhook_fails(): void
    {
        $result = $this->evaluate([$this->webhook(['status' => 'paused'])]);

        $this->assertSame('fail', $result['status']);
        $this->assertStringContainsString('paused', $result['message']);
    }

    public function test_a_webhook_that_names_another_store_fails(): void
    {
        $result = $this->evaluate([$this->webhook(['delivery_url' => 'https://main.example/wp-json/wc-multi-store-sync/v1/webhook/order?store_url=https%3A%2F%2Fsister.example'])]);

        $this->assertSame('fail', $result['status']);
        $this->assertStringContainsString('another store', $result['message']);
    }

    public function test_an_order_created_webhook_only_warns_that_returns_cannot_arrive(): void
    {
        $result = $this->evaluate([$this->webhook(['topic' => 'order.created'])]);

        $this->assertSame('warning', $result['status']);
        $this->assertStringContainsString('Order updated', $result['message']);
    }

    public function test_one_working_webhook_is_enough(): void
    {
        $result = $this->evaluate([
            $this->webhook(['id' => 1, 'status' => 'disabled']),
            $this->webhook(['id' => 2, 'topic' => 'order.created']),
            $this->webhook(['id' => 3]),
        ]);

        $this->assertSame('pass', $result['status']);
    }

    public function test_url_spellings_of_the_same_store_match(): void
    {
        foreach ([
            'https://main.example/wp-json/wc-multi-store-sync/v1/webhook/order?store_url=https://child.example/',
            'https://MAIN.example/?rest_route=/wc-multi-store-sync/v1/webhook/order&store_url=https%253A%252F%252Fchild.example',
        ] as $url) {
            $this->assertSame('pass', $this->evaluate([$this->webhook(['delivery_url' => $url])])['status'], $url);
        }
    }

    public function test_check_reads_the_remote_webhooks(): void
    {
        Functions\when('rest_url')->alias(fn($path) => 'https://main.example/wp-json/' . $path);
        Functions\when('add_query_arg')->alias(fn(array $args, string $url) => $url . '?' . http_build_query($args, '', '&', PHP_QUERY_RFC3986));
        $api = Mockery::mock(WC_Multi_Store_API_Client::class);
        $api->shouldReceive('get')->once()->with('webhooks', ['per_page' => 100])->andReturn([$this->webhook()]);

        $this->assertSame('pass', WC_Multi_Store_Order_Webhook_Check::check($api, self::STORE)['status']);
    }

    public function test_a_store_whose_webhooks_cannot_be_read_only_warns(): void
    {
        $api = Mockery::mock(WC_Multi_Store_API_Client::class);
        $api->shouldReceive('get')->andReturn(new WP_Error('woocommerce_rest_cannot_view', 'Sorry, you cannot list resources.'));

        $result = WC_Multi_Store_Order_Webhook_Check::check($api, self::STORE);

        $this->assertSame('warning', $result['status']);
        $this->assertStringContainsString('cannot list resources', $result['message']);
    }

    public function test_the_alert_has_a_readable_label(): void
    {
        $this->assertSame('orders not arriving', WC_Multi_Store_API_Monitor::alert_label('order_webhook'));
    }
}
