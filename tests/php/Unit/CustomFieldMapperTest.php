<?php
/**
 * Unit tests for WC_Multi_Store_Custom_Field_Mapper
 */

use Brain\Monkey;
use Brain\Monkey\Functions;

class CustomFieldMapperTest extends WC_Multi_Store_TestCase
{
    /**
     * Test get_excluded_meta_keys returns expected keys
     */
    public function test_get_excluded_meta_keys_returns_expected_keys(): void
    {
        // Use reflection to test private method
        $reflection = new ReflectionClass('WC_Multi_Store_Custom_Field_Mapper');
        $method = $reflection->getMethod('get_excluded_meta_keys');

        $excluded_keys = $method->invoke(null);

        // Check that WooCommerce internal keys are excluded
        $expected_excluded = array(
            '_sku',
            '_regular_price',
            '_sale_price',
            '_price',
            '_stock',
            '_stock_status',
            '_manage_stock',
            '_weight',
            '_length',
            '_width',
            '_height',
            '_edit_lock',
            '_edit_last',
            '_thumbnail_id',
        );

        foreach ($expected_excluded as $key) {
            $this->assertContains($key, $excluded_keys, "Expected {$key} to be in excluded keys");
        }
    }

    /**
     * Test sync_custom_fields returns success for empty mapping
     */
    public function test_sync_custom_fields_empty_mapping_returns_success(): void
    {
        $result = WC_Multi_Store_Custom_Field_Mapper::sync_custom_fields(123, array(), null, 456);

        $this->assertTrue($result['success']);
        $this->assertEquals(0, $result['fields_synced']);
        $this->assertStringContainsString('No custom fields configured', $result['message']);
    }

    /**
     * Test sync_custom_fields returns success for empty array mapping
     */
    public function test_sync_custom_fields_empty_array_mapping_returns_success(): void
    {
        $result = WC_Multi_Store_Custom_Field_Mapper::sync_custom_fields(123, [], null, 456);

        $this->assertTrue($result['success']);
        $this->assertEquals(0, $result['fields_synced']);
    }

    /**
     * Test format_acf_value returns value unchanged for unknown types
     */
    public function test_format_acf_value_unknown_type(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Custom_Field_Mapper');
        $method = $reflection->getMethod('format_acf_value');

        $value = 'test_value';
        $field_object = array('type' => 'text');

        $result = $method->invoke(null, $value, $field_object);

        $this->assertEquals($value, $result);
    }

    /**
     * Test format_acf_value handles repeater type
     */
    public function test_format_acf_value_repeater(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Custom_Field_Mapper');
        $method = $reflection->getMethod('format_acf_value');

        $value = array(array('row1' => 'data1'), array('row2' => 'data2'));
        $field_object = array('type' => 'repeater');

        $result = $method->invoke(null, $value, $field_object);

        $this->assertEquals($value, $result);
    }

    /**
     * Test format_acf_value handles group type
     */
    public function test_format_acf_value_group(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Custom_Field_Mapper');
        $method = $reflection->getMethod('format_acf_value');

        $value = array('field1' => 'value1', 'field2' => 'value2');
        $field_object = array('type' => 'group');

        $result = $method->invoke(null, $value, $field_object);

        $this->assertEquals($value, $result);
    }

    /**
     * Test format_acf_value handles date_picker type
     */
    public function test_format_acf_value_date_picker(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Custom_Field_Mapper');
        $method = $reflection->getMethod('format_acf_value');

        $value = '2025-01-26';
        $field_object = array('type' => 'date_picker');

        $result = $method->invoke(null, $value, $field_object);

        $this->assertEquals($value, $result);
    }

    /**
     * Test format_acf_value handles image type with numeric value
     */
    public function test_format_acf_value_image_numeric(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Custom_Field_Mapper');
        $method = $reflection->getMethod('format_acf_value');

        $attachment_id = 123;
        $field_object = array('type' => 'image');

        Functions\expect('wp_get_attachment_url')
            ->once()
            ->with($attachment_id)
            ->andReturn('https://example.com/image.jpg');

        $result = $method->invoke(null, $attachment_id, $field_object);

        $this->assertEquals('https://example.com/image.jpg', $result);
    }

    /**
     * Test format_acf_value handles gallery type with array of IDs
     */
    public function test_format_acf_value_gallery(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Custom_Field_Mapper');
        $method = $reflection->getMethod('format_acf_value');

        $attachment_ids = array(1, 2, 3);
        $field_object = array('type' => 'gallery');

        Functions\expect('wp_get_attachment_url')
            ->times(3)
            ->andReturnValues(array(
                'https://example.com/image1.jpg',
                'https://example.com/image2.jpg',
                'https://example.com/image3.jpg',
            ));

        $result = $method->invoke(null, $attachment_ids, $field_object);

        $this->assertIsArray($result);
        $this->assertCount(3, $result);
        $this->assertEquals('https://example.com/image1.jpg', $result[0]);
    }

    /**
     * Test format_acf_value handles empty field type
     */
    public function test_format_acf_value_empty_type(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Custom_Field_Mapper');
        $method = $reflection->getMethod('format_acf_value');

        $value = 'test_value';
        $field_object = array();

        $result = $method->invoke(null, $value, $field_object);

        $this->assertEquals($value, $result);
    }

    /**
     * Test format_acf_value handles post_object type with single numeric value
     */
    public function test_format_acf_value_post_object_single(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Custom_Field_Mapper');
        $method = $reflection->getMethod('format_acf_value');

        $post_id = 456;
        $field_object = array('type' => 'post_object');

        $mock_post = new stdClass();
        $mock_post->post_title = 'Test Post';

        Functions\expect('get_post')
            ->once()
            ->with($post_id)
            ->andReturn($mock_post);

        $result = $method->invoke(null, $post_id, $field_object);

        $this->assertEquals('Test Post', $result);
    }

    /**
     * Test format_acf_value handles taxonomy type with single term ID
     */
    public function test_format_acf_value_taxonomy_single(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Custom_Field_Mapper');
        $method = $reflection->getMethod('format_acf_value');

        $term_id = 789;
        $field_object = array('type' => 'taxonomy');

        $mock_term = new stdClass();
        $mock_term->name = 'Test Category';

        // get_term returns a valid term object, is_wp_error will correctly return false
        Functions\expect('get_term')
            ->once()
            ->with($term_id)
            ->andReturn($mock_term);

        $result = $method->invoke(null, $term_id, $field_object);

        $this->assertEquals('Test Category', $result);
    }

    /**
     * Test format_acf_value handles taxonomy type with array of term IDs
     */
    public function test_format_acf_value_taxonomy_array(): void
    {
        $reflection = new ReflectionClass('WC_Multi_Store_Custom_Field_Mapper');
        $method = $reflection->getMethod('format_acf_value');

        $term_ids = array(1, 2);
        $field_object = array('type' => 'taxonomy');

        $term1 = new stdClass();
        $term1->name = 'Category 1';
        $term2 = new stdClass();
        $term2->name = 'Category 2';

        // get_term returns valid term objects, is_wp_error will correctly return false
        Functions\expect('get_term')
            ->times(2)
            ->andReturnValues(array($term1, $term2));

        $result = $method->invoke(null, $term_ids, $field_object);

        $this->assertIsArray($result);
        $this->assertCount(2, $result);
        $this->assertContains('Category 1', $result);
        $this->assertContains('Category 2', $result);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Functions\when('add_action')->justReturn(true);
        Functions\when('maybe_unserialize')->alias(function ($data) {
            if (is_string($data)) {
                $result = @unserialize($data);
                return $result !== false ? $result : $data;
            }
            return $data;
        });
    }

    // ── get_product_custom_fields ────────────────────────────────

    public function test_get_product_custom_fields_returns_fields(): void
    {
        // get_post_meta() already unserializes each value (unlike raw SQL,
        // which needs an explicit maybe_unserialize() call).
        Functions\when('get_post_meta')->alias(function ($product_id) {
            return [
                '_sku' => ['ABC-123'], // underscore-prefixed WC-internal field, must be excluded
                'custom_color' => ['red'],
                'custom_size' => ['L'],
                'custom_data' => [['key' => 'value']],
            ];
        });

        $result = WC_Multi_Store_Custom_Field_Mapper::get_product_custom_fields(42);

        $this->assertIsArray($result);
        $this->assertArrayNotHasKey('_sku', $result);
        $this->assertEquals('red', $result['custom_color']);
        $this->assertEquals('L', $result['custom_size']);
        $this->assertIsArray($result['custom_data']);
        $this->assertEquals('value', $result['custom_data']['key']);
    }

    public function test_get_product_custom_fields_empty(): void
    {
        Functions\when('get_post_meta')->justReturn([]);

        $result = WC_Multi_Store_Custom_Field_Mapper::get_product_custom_fields(42);

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function test_get_product_custom_fields_respects_excluded_meta_keys_filter(): void
    {
        Functions\when('get_post_meta')->justReturn([
            'custom_color' => ['red'],
            'excluded_by_filter' => ['hidden'],
        ]);
        Functions\when('apply_filters')->alias(function ($tag, $value) {
            return $tag === 'wc_mss_excluded_meta_keys' ? [...$value, 'excluded_by_filter'] : $value;
        });

        $result = WC_Multi_Store_Custom_Field_Mapper::get_product_custom_fields(42);

        $this->assertArrayHasKey('custom_color', $result);
        $this->assertArrayNotHasKey('excluded_by_filter', $result);
    }

    // ── sync_custom_fields edge cases ────────────────────────────

    public function test_sync_custom_fields_with_no_matching_fields(): void
    {
        // Product has no matching custom fields
        Functions\when('get_post_meta')->justReturn(['unrelated_field' => ['value']]);

        $mock_api = \Mockery::mock('WC_Multi_Store_API_Client');
        // Should NOT call update_product since no fields match mapping
        $mock_api->shouldNotReceive('update_product');

        $result = WC_Multi_Store_Custom_Field_Mapper::sync_custom_fields(
            42,
            ['nonexistent_field' => 'remote_field'],
            $mock_api,
            100
        );

        $this->assertTrue($result['success']);
        $this->assertEquals(0, $result['fields_synced']);
    }

    public function test_sync_custom_fields_api_error(): void
    {
        Functions\when('get_post_meta')->justReturn(['my_color' => ['blue']]);

        $mock_api = \Mockery::mock('WC_Multi_Store_API_Client');
        $mock_api->shouldReceive('update_product')
            ->andReturn(new \WP_Error('api_error', 'Unauthorized'));

        $result = WC_Multi_Store_Custom_Field_Mapper::sync_custom_fields(
            42,
            ['my_color' => 'remote_color'],
            $mock_api,
            100
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Unauthorized', $result['message']);
    }
}
