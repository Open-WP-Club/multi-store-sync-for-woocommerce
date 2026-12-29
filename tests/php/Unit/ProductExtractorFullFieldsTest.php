<?php
/**
 * Fields a full product sync sends besides the basics, and the empty values
 * it sends so that what was removed locally is removed on the remote store.
 */

use Brain\Monkey\Functions;

if (!class_exists('WC_MSS_Test_Product_With_Gtin')) {
    class WC_MSS_Test_Product_With_Gtin extends WC_Product {
        public function get_global_unique_id(string $context = 'view'): string { return ''; }
    }
}

if (!class_exists('WC_Product_External')) {
    class WC_Product_External extends WC_Product {
        public function get_product_url(string $context = 'view'): string { return ''; }
        public function get_button_text(string $context = 'view'): string { return ''; }
    }
}

class ProductExtractorFullFieldsTest extends WC_Multi_Store_TestCase
{
    use WC_Multi_Store_Mocks_Product_Fields;

    private WC_Multi_Store_Product_Extractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->extractor = new WC_Multi_Store_Product_Extractor(false);
        Functions\when('get_transient')->justReturn(false);
        Functions\when('get_option')->justReturn([]);
        Functions\when('get_terms')->justReturn([]);
    }

    private function product(string $type = 'simple', string $class = 'WC_Product'): \Mockery\MockInterface
    {
        $product = \Mockery::mock($class);
        $this->allowFullProductFields($product);
        $product->shouldReceive('get_id')->andReturn(10)->byDefault();
        $product->shouldReceive('get_name')->andReturn('Mug')->byDefault();
        $product->shouldReceive('get_slug')->andReturn('mug')->byDefault();
        $product->shouldReceive('get_type')->andReturn($type)->byDefault();
        $product->shouldReceive('is_type')->andReturnUsing(fn($t) => $t === $type)->byDefault();
        $product->shouldReceive('is_featured')->andReturn(false)->byDefault();
        $product->shouldReceive('get_catalog_visibility')->andReturn('visible')->byDefault();
        $product->shouldReceive('get_sku')->andReturn('MUG-1')->byDefault();
        $product->shouldReceive('get_regular_price')->andReturn('20')->byDefault();
        $product->shouldReceive('managing_stock')->andReturn(false)->byDefault();
        $product->shouldReceive('get_stock_status')->andReturn('instock')->byDefault();

        return $product;
    }

    public function test_sends_the_other_product_settings(): void
    {
        $product = $this->product();
        $product->shouldReceive('get_sold_individually')->andReturn(true);
        $product->shouldReceive('get_purchase_note')->andReturn('Thanks!');
        $product->shouldReceive('get_menu_order')->andReturn(7);
        $product->shouldReceive('get_reviews_allowed')->andReturn(false);
        $product->shouldReceive('get_backorders')->andReturn('notify');
        $product->shouldReceive('get_low_stock_amount')->with('edit')->andReturn('3');

        $data = $this->extractor->get_full_product_data($product);

        $this->assertTrue($data['sold_individually']);
        $this->assertSame('Thanks!', $data['purchase_note']);
        $this->assertSame(7, $data['menu_order']);
        $this->assertFalse($data['reviews_allowed']);
        $this->assertSame('notify', $data['backorders'], 'Backorders are sent even when stock is not managed');
        $this->assertSame(3, $data['low_stock_amount']);
    }

    public function test_no_low_stock_amount_is_sent_as_null_to_clear_it(): void
    {
        $data = $this->extractor->get_full_product_data($this->product());

        $this->assertArrayHasKey('low_stock_amount', $data);
        $this->assertNull($data['low_stock_amount']);
    }

    public function test_sends_empty_values_so_removed_data_is_cleared_remotely(): void
    {
        $data = $this->extractor->get_full_product_data($this->product());

        $this->assertSame('', $data['weight']);
        $this->assertSame(['length' => '', 'width' => '', 'height' => ''], $data['dimensions']);
        $this->assertSame('', $data['shipping_class']);
        $this->assertSame([], $data['categories']);
        $this->assertSame([], $data['tags']);
        $this->assertSame([], $data['attributes']);
        $this->assertSame([], $data['images']);
        $this->assertFalse($data['virtual']);
        $this->assertFalse($data['downloadable']);
        $this->assertSame('', $data['sale_price']);
        $this->assertNull($data['date_on_sale_from']);
        $this->assertNull($data['date_on_sale_to']);
    }

    public function test_reads_weight_and_dimensions_in_the_edit_context(): void
    {
        $product = $this->product();
        $product->shouldReceive('get_weight')->with('edit')->andReturn('1.2');
        $product->shouldReceive('get_length')->with('edit')->andReturn('10');
        $product->shouldReceive('get_width')->with('edit')->andReturn('5');
        $product->shouldReceive('get_height')->with('edit')->andReturn('');

        $data = $this->extractor->get_full_product_data($product);

        $this->assertSame('1.2', $data['weight']);
        $this->assertSame(['length' => '10', 'width' => '5', 'height' => ''], $data['dimensions']);
    }

    public function test_sends_the_shipping_class_slug(): void
    {
        $product = $this->product();
        $product->shouldReceive('get_shipping_class_id')->andReturn(4);
        Functions\expect('get_term')->with(4, 'product_shipping_class')->andReturn((object) ['slug' => 'heavy']);

        $data = $this->extractor->get_full_product_data($product);

        $this->assertSame('heavy', $data['shipping_class']);
    }

    public function test_sends_a_scheduled_sale_before_it_starts(): void
    {
        $product = $this->product();
        $product->shouldReceive('is_on_sale')->never();
        $product->shouldReceive('get_sale_price')->with('edit')->andReturn('15');
        $from = new class { public function date(string $f): string { return '2027-01-10 00:00:00'; } };
        $to = new class { public function date(string $f): string { return '2027-01-20 23:59:59'; } };
        $product->shouldReceive('get_date_on_sale_from')->with('edit')->andReturn($from);
        $product->shouldReceive('get_date_on_sale_to')->with('edit')->andReturn($to);

        $data = $this->extractor->get_price_data($product);

        $this->assertSame('15', $data['sale_price']);
        $this->assertSame('2027-01-10 00:00:00', $data['date_on_sale_from']);
        $this->assertSame('2027-01-20 23:59:59', $data['date_on_sale_to']);
    }

    public function test_external_product_sends_its_link_and_button_text(): void
    {
        $product = $this->product('external', 'WC_Product_External');
        $product->shouldReceive('get_product_url')->with('edit')->andReturn('https://maker.example/mug');
        $product->shouldReceive('get_button_text')->with('edit')->andReturn('Buy at the maker');

        $data = $this->extractor->get_full_product_data($product);

        $this->assertSame('https://maker.example/mug', $data['external_url']);
        $this->assertSame('Buy at the maker', $data['button_text']);
    }

    public function test_other_products_send_no_external_link(): void
    {
        $data = $this->extractor->get_full_product_data($this->product());

        $this->assertArrayNotHasKey('external_url', $data);
        $this->assertArrayNotHasKey('button_text', $data);
    }

    public function test_sends_the_gtin_when_woocommerce_has_it(): void
    {
        $product = $this->product('simple', 'WC_MSS_Test_Product_With_Gtin');
        $product->shouldReceive('get_global_unique_id')->with('edit')->andReturn('5901234123457');

        $data = $this->extractor->get_full_product_data($product);

        $this->assertSame('5901234123457', $data['global_unique_id']);
    }

    public function test_leaves_the_gtin_out_on_woocommerce_without_it(): void
    {
        $data = $this->extractor->get_full_product_data($this->product());

        $this->assertArrayNotHasKey('global_unique_id', $data);
    }

    public function test_downloadable_product_is_not_marked_downloadable_while_file_sync_is_off(): void
    {
        $product = $this->product();
        $product->shouldReceive('is_downloadable')->andReturn(true);

        $data = $this->extractor->get_full_product_data($product);

        $this->assertArrayNotHasKey('downloadable', $data);
        $this->assertArrayNotHasKey('downloads', $data);
    }

    public function test_attributes_carry_their_position(): void
    {
        $attribute = \Mockery::mock('WC_Product_Attribute');
        $attribute->shouldReceive('get_name')->andReturn('Material');
        $attribute->shouldReceive('get_position')->andReturn(2);
        $attribute->shouldReceive('get_visible')->andReturn(true);
        $attribute->shouldReceive('get_variation')->andReturn(false);
        $attribute->shouldReceive('is_taxonomy')->andReturn(false);
        $attribute->shouldReceive('get_options')->andReturn(['Clay']);

        $result = $this->extractor->format_attributes(['material' => $attribute]);

        $this->assertSame(2, $result[0]['position']);
    }

    public function test_attribute_position_change_counts_as_an_attribute_change(): void
    {
        $make = function (int $position): \Mockery\MockInterface {
            $attribute = \Mockery::mock('WC_Product_Attribute');
            $attribute->shouldReceive('get_name')->andReturn('Material');
            $attribute->shouldReceive('get_position')->andReturn($position);
            $attribute->shouldReceive('get_visible')->andReturn(true);
            $attribute->shouldReceive('get_variation')->andReturn(false);
            $attribute->shouldReceive('get_options')->andReturn(['Clay']);
            return $attribute;
        };
        $saved = null;
        Functions\when('update_post_meta')->alias(function ($id, $key, $value) use (&$saved) {
            $saved = $value;
            return true;
        });
        Functions\when('get_post_meta')->alias(function () use (&$saved) {
            return $saved;
        });

        $before = $this->product();
        $before->shouldReceive('get_attributes')->andReturn(['material' => $make(0)]);
        $this->extractor->save_synced_attributes_hash($before, 'https://store1.com');

        $after = $this->product();
        $after->shouldReceive('get_attributes')->andReturn(['material' => $make(1)]);

        $this->assertTrue($this->extractor->have_attributes_changed($after, 'https://store1.com'));
        $this->assertFalse($this->extractor->have_attributes_changed($before, 'https://store1.com'));
    }

    public function test_price_quantity_categories_sends_empty_terms_to_clear_them(): void
    {
        $product = $this->product();
        $product->shouldReceive('get_stock_quantity')->andReturn(null);

        $data = $this->extractor->build_product_data($product, 'price_quantity_categories');

        $this->assertSame([], $data['categories']);
        $this->assertSame([], $data['tags']);
    }

    // ── variations ───────────────────────────────────────────────

    private function variation(): \Mockery\MockInterface
    {
        $variation = \Mockery::mock('WC_Product_Variation');
        $this->allowFullProductFields($variation);
        $variation->shouldReceive('get_sku')->andReturn('MUG-1-RED')->byDefault();
        $variation->shouldReceive('get_regular_price')->andReturn('20')->byDefault();
        $variation->shouldReceive('managing_stock')->andReturn(false)->byDefault();
        $variation->shouldReceive('get_stock_status')->andReturn('instock')->byDefault();
        $variation->shouldReceive('get_variation_attributes')->andReturn([])->byDefault();

        return $variation;
    }

    public function test_full_variation_sends_its_own_settings(): void
    {
        $variation = $this->variation();
        $variation->shouldReceive('get_description')->with('edit')->andReturn('Red glaze');
        $variation->shouldReceive('get_status')->with('edit')->andReturn('private');
        $variation->shouldReceive('get_menu_order')->with('edit')->andReturn(3);
        $variation->shouldReceive('get_backorders')->with('edit')->andReturn('yes');
        $variation->shouldReceive('get_low_stock_amount')->with('edit')->andReturn(2);
        $variation->shouldReceive('get_weight')->with('edit')->andReturn('0.4');
        $variation->shouldReceive('get_length')->with('edit')->andReturn('9');
        $variation->shouldReceive('get_width')->with('edit')->andReturn('');
        $variation->shouldReceive('get_height')->with('edit')->andReturn('11');
        $variation->shouldReceive('get_tax_class')->with('edit')->andReturn('reduced-rate');
        $variation->shouldReceive('get_shipping_class_id')->with('edit')->andReturn(4);
        $variation->shouldReceive('is_virtual')->andReturn(true);
        Functions\expect('get_term')->with(4, 'product_shipping_class')->andReturn((object) ['slug' => 'fragile']);

        $data = $this->extractor->build_variation_data($variation);

        $this->assertSame('Red glaze', $data['description']);
        $this->assertSame('private', $data['status']);
        $this->assertSame(3, $data['menu_order']);
        $this->assertSame('yes', $data['backorders']);
        $this->assertSame(2, $data['low_stock_amount']);
        $this->assertSame('0.4', $data['weight']);
        $this->assertSame(['length' => '9', 'width' => '', 'height' => '11'], $data['dimensions']);
        $this->assertSame('reduced-rate', $data['tax_class']);
        $this->assertSame('fragile', $data['shipping_class']);
        $this->assertTrue($data['virtual']);
        $this->assertFalse($data['downloadable']);
    }

    public function test_full_variation_with_values_from_the_parent_sends_them_empty(): void
    {
        $data = $this->extractor->build_variation_data($this->variation());

        $this->assertSame('', $data['weight'], 'Empty means "same as parent"');
        $this->assertSame('', $data['shipping_class'], 'Empty means "same as parent"');
        $this->assertNull($data['low_stock_amount']);
        $this->assertSame([], $data['image'], 'An empty image removes the remote one');
    }

    public function test_variation_with_a_deleted_image_is_synced_without_it(): void
    {
        $variation = $this->variation();
        $variation->shouldReceive('get_image_id')->andReturn(77);
        $variation->shouldReceive('get_id')->andReturn(70);
        Functions\when('wp_get_attachment_url')->justReturn(false);
        Functions\when('get_post_type')->justReturn(false);

        $data = $this->extractor->build_variation_data($variation);

        $this->assertSame([], $data['image']);
    }

    public function test_variation_image_without_a_file_is_synced_without_it(): void
    {
        $variation = $this->variation();
        $variation->shouldReceive('get_image_id')->andReturn(77);
        $variation->shouldReceive('get_id')->andReturn(70);
        Functions\when('wp_get_attachment_url')->justReturn(false);
        Functions\when('get_post_type')->justReturn('attachment');
        Functions\when('get_post_meta')->justReturn('');

        $data = $this->extractor->build_variation_data($variation);

        $this->assertSame([], $data['image']);
    }

    public function test_variation_image_without_url_stops_the_sync(): void
    {
        $variation = $this->variation();
        $variation->shouldReceive('get_image_id')->andReturn(77);
        Functions\when('wp_get_attachment_url')->justReturn(false);
        Functions\when('get_post_type')->justReturn('attachment');
        Functions\when('get_post_meta')->alias(fn($id, $key = '') => $key === '_wp_attached_file' ? '2026/12/img.jpg' : '');

        $this->expectExceptionMessage('Variation image attachment 77 has no usable URL');
        $this->extractor->build_variation_data($variation);
    }

    public function test_full_variation_sends_the_sale_schedule(): void
    {
        $variation = $this->variation();
        $variation->shouldReceive('get_sale_price')->with('edit')->andReturn('12');
        $from = new class { public function date(string $f): string { return '2027-02-01 00:00:00'; } };
        $variation->shouldReceive('get_date_on_sale_from')->with('edit')->andReturn($from);

        $data = $this->extractor->build_variation_data($variation);

        $this->assertSame('12', $data['sale_price']);
        $this->assertSame('2027-02-01 00:00:00', $data['date_on_sale_from']);
        $this->assertNull($data['date_on_sale_to']);
    }

    public function test_light_variation_sync_sends_no_extra_fields(): void
    {
        $data = $this->extractor->build_variation_data($this->variation(), 'price_quantity');

        $this->assertArrayNotHasKey('weight', $data);
        $this->assertArrayNotHasKey('description', $data);
        $this->assertArrayNotHasKey('shipping_class', $data);
    }
}
