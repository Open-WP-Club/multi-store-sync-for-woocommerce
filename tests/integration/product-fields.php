<?php
/**
 * End-to-end check of what a full product sync carries to a real remote
 * WooCommerce store, and of what it clears there.
 *
 * Run only through tests/integration/run.sh, inside disposable containers:
 *   target setup-target         prints APP_PASSWORD=... for media uploads
 *   source setup-source <pass>  builds the catalog on the main store
 *   source sync                 full sync of every fixture, twice
 *   target verify-create
 *   source clear                removes data locally, then syncs again
 *   target verify-clear
 */
if (!defined('WP_CLI') || !WP_CLI || !defined('ABSPATH') || wp_get_environment_type() !== 'local') {
    exit;
}

const MSS_FIELDS_STORE = 'http://target';
const MSS_FIELDS_SALE_FROM = '2031-03-01 00:00:00';
const MSS_FIELDS_SALE_TO = '2031-03-10 23:59:59';
const MSS_FIELDS_GTIN = '5901234123457';

function mss_fields_check(bool $condition, string $message, mixed $actual = null): void {
    if (!$condition) {
        throw new RuntimeException($message . ($actual !== null ? ' — got ' . wp_json_encode($actual) : ''));
    }
}

function mss_fields_same(mixed $expected, mixed $actual, string $what): void {
    mss_fields_check($expected === $actual, $what . ': expected ' . wp_json_encode($expected), $actual);
}

function mss_fields_product(string $sku): WC_Product {
    $id = wc_get_product_id_by_sku($sku);
    $product = $id ? wc_get_product($id) : null;
    mss_fields_check($product instanceof WC_Product, 'Product missing: ' . $sku);
    return $product;
}

/** @param list<int> $ids */
function mss_fields_skus(array $ids): array {
    $skus = array_map(static fn(int $id): string => (string) wc_get_product($id)?->get_sku(), $ids);
    sort($skus);
    return $skus;
}

function mss_fields_term_slugs(int $product_id, string $taxonomy): array {
    $slugs = wp_get_post_terms($product_id, $taxonomy, ['fields' => 'slugs']);
    mss_fields_check(!is_wp_error($slugs), 'Could not read ' . $taxonomy);
    sort($slugs);
    return $slugs;
}

function mss_fields_image(string $title, string $alt, array $rgb): int {
    $upload = wp_upload_dir();
    wp_mkdir_p($upload['path']);
    $file = $upload['path'] . '/' . sanitize_title($title) . '.png';
    $image = imagecreatetruecolor(16, 16);
    imagefill($image, 0, 0, imagecolorallocate($image, ...$rgb));
    imagepng($image, $file);
    $id = wp_insert_attachment(['post_title' => $title, 'post_mime_type' => 'image/png', 'post_status' => 'inherit'], $file);
    mss_fields_check(is_int($id) && $id > 0, 'Could not create image ' . $title);
    require_once ABSPATH . 'wp-admin/includes/image.php';
    wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $file));
    update_post_meta($id, '_wp_attachment_image_alt', $alt);
    return $id;
}

function mss_fields_term(string $taxonomy, string $name, string $slug, int $parent = 0): int {
    $existing = get_term_by('slug', $slug, $taxonomy);
    if ($existing) {
        return $existing->term_id;
    }
    $term = wp_insert_term($name, $taxonomy, ['slug' => $slug, 'parent' => $parent]);
    mss_fields_check(!is_wp_error($term), 'Could not create ' . $taxonomy . ' ' . $slug, is_wp_error($term) ? $term->get_error_message() : null);
    return (int) $term['term_id'];
}

function mss_fields_attribute(string $name, string $slug, array $terms): void {
    if (!wc_attribute_taxonomy_id_by_name($slug)) {
        $id = wc_create_attribute(['name' => $name, 'slug' => $slug]);
        mss_fields_check(!is_wp_error($id), 'Could not create attribute ' . $slug);
    }
    register_taxonomy('pa_' . $slug, ['product']);
    foreach ($terms as $term_slug => $term_name) {
        mss_fields_term('pa_' . $slug, $term_name, $term_slug);
    }
}

function mss_fields_global(string $taxonomy, array $term_slugs, int $position, bool $variation): WC_Product_Attribute {
    $attribute = new WC_Product_Attribute();
    $attribute->set_id(wc_attribute_taxonomy_id_by_name($taxonomy));
    $attribute->set_name($taxonomy);
    $attribute->set_options(array_map(static fn(string $slug): int => get_term_by('slug', $slug, $taxonomy)->term_id, $term_slugs));
    $attribute->set_position($position);
    $attribute->set_visible(true);
    $attribute->set_variation($variation);
    return $attribute;
}

function mss_fields_simple(string $sku, string $name): WC_Product_Simple {
    $id = wc_get_product_id_by_sku($sku);
    $product = $id ? wc_get_product($id) : new WC_Product_Simple();
    $product->set_name($name);
    $product->set_sku($sku);
    $product->set_regular_price('10');
    $product->set_status('publish');
    $product->save();
    return $product;
}

/** Full sync of one product, which must succeed. */
function mss_fields_sync(string $sku): void {
    $stores = WC_Multi_Store_Settings::get_active_stores();
    mss_fields_check(isset($stores[MSS_FIELDS_STORE]), 'Target store is not active');
    $result = (new WC_Multi_Store_Sync_Engine())->sync_product_to_store(mss_fields_product($sku), MSS_FIELDS_STORE, $stores[MSS_FIELDS_STORE], 'full_product');
    mss_fields_check(!empty($result['success']), 'Sync of ' . $sku . ' failed', $result['message'] ?? $result);
    WP_CLI::log('synced ' . $sku . ': ' . ($result['action'] ?? ''));
}

$stage = $args[0] ?? '';

if ($stage === 'setup-target') {
    // Different local IDs than the main store for every kind of record.
    wc_create_attribute(['name' => 'Target filler', 'slug' => 'mss-target-filler']);
    mss_fields_attribute('MSS Material', 'mss-material', ['stone' => 'Stone']);
    mss_fields_check(taxonomy_exists('product_brand'), 'The target store has no product brands');
    mss_fields_term('product_brand', 'Target filler brand', 'mss-target-filler-brand');
    mss_fields_term('product_brand', 'Acme Group', 'acme-group');
    mss_fields_term('product_shipping_class', 'Target filler class', 'mss-target-filler-class');
    mss_fields_term('product_shipping_class', 'Heavy', 'mss-fields-heavy');
    mss_fields_simple('MSS-F-TARGET-FILLER', 'Target filler product');

    [$password] = WP_Application_Passwords::create_new_application_password(1, ['name' => 'mss-fields-' . wp_generate_password(6, false)]);
    WP_CLI::line('APP_PASSWORD=' . $password);
} elseif ($stage === 'setup-source') {
    $password = (string) ($args[1] ?? '');
    mss_fields_check($password !== '', 'Pass the target application password');
    $settings = (array) get_option('wc_multi_store_sync_settings', []);
    update_option('wc_multi_store_sync_settings', array_merge($settings, [
        'enabled' => true,
        'image_proxy_enabled' => true,
        'category_auto_create' => true,
        'primary_authoritative' => false,
    ]));
    // The whole store entry, whatever earlier scenarios left configured.
    update_option('wc_multi_store_sync_stores', [MSS_FIELDS_STORE => [
        'store_url' => MSS_FIELDS_STORE, 'status' => 'active', 'auth_method' => 'basic_auth',
        'consumer_key' => 'ck_integration', 'consumer_secret' => 'cs_integration',
        'wp_username' => 'integration', 'wp_app_password' => $password,
    ]]);
    WC_Multi_Store_Settings::clear_static_cache();

    mss_fields_check(taxonomy_exists('product_brand'), 'The main store has no product brands');
    $group = mss_fields_term('product_brand', 'Acme Group', 'acme-group');
    $kids = mss_fields_term('product_brand', 'Acme Kids', 'acme-kids', $group);
    $heavy = mss_fields_term('product_shipping_class', 'Heavy', 'mss-fields-heavy');
    $category = mss_fields_term('product_cat', 'MSS Fields Mugs', 'mss-fields-mugs');
    $tag = mss_fields_term('product_tag', 'MSS Fields Gift', 'mss-fields-gift');
    // Size is not on the target store: the sync must create it there.
    mss_fields_attribute('MSS Size', 'mss-size', ['s' => 'S', 'l' => 'L']);
    mss_fields_attribute('MSS Material', 'mss-material', ['clay' => 'Clay']);

    $cup = mss_fields_simple('MSS-F-CUP', 'Fields cup');
    $saucer = mss_fields_simple('MSS-F-SAUCER', 'Fields saucer');
    // Never synced: links to it are left out on the target store.
    $spoon = mss_fields_simple('MSS-F-SPOON', 'Fields spoon');
    $no_sku = new WC_Product_Simple();
    $no_sku->set_name('Fields product without SKU');
    $no_sku->set_status('publish');
    $no_sku->save();

    $main = mss_fields_simple('MSS-F-MAIN', 'Fields mug');
    $main->set_description('A mug with every field set.');
    $main->set_short_description('Every field.');
    $main->set_sale_price('15');
    $main->set_regular_price('20');
    $main->set_date_on_sale_from(MSS_FIELDS_SALE_FROM);
    $main->set_date_on_sale_to(MSS_FIELDS_SALE_TO);
    $main->set_manage_stock(true);
    $main->set_stock_quantity(10);
    $main->set_backorders('notify');
    $main->set_low_stock_amount(3);
    $main->set_sold_individually(true);
    $main->set_weight('1.5');
    $main->set_length('10');
    $main->set_width('5');
    $main->set_height('2');
    $main->set_tax_class('reduced-rate');
    $main->set_shipping_class_id($heavy);
    $main->set_purchase_note('Thank you for buying the mug.');
    $main->set_menu_order(7);
    $main->set_reviews_allowed(false);
    $main->set_global_unique_id(MSS_FIELDS_GTIN);
    $main->set_category_ids([$category]);
    $main->set_tag_ids([$tag]);
    $main->set_image_id(mss_fields_image('Fields red mug', 'A red mug on a table', [200, 30, 30]));
    $finish = new WC_Product_Attribute();
    $finish->set_name('Finish');
    $finish->set_options(['Matte']);
    $finish->set_position(1);
    $finish->set_visible(true);
    $main->set_attributes([mss_fields_global('pa_mss-material', ['clay'], 0, false), $finish]);
    $main->set_upsell_ids([$cup->get_id(), $saucer->get_id(), $spoon->get_id(), $no_sku->get_id()]);
    $main->set_cross_sell_ids([$saucer->get_id()]);
    $main->save();
    wp_set_object_terms($main->get_id(), [$kids], 'product_brand');

    $external = new WC_Product_External();
    $external->set_name('Fields maker mug');
    $external->set_sku('MSS-F-EXT');
    $external->set_regular_price('30');
    $external->set_product_url('https://maker.example/mug');
    $external->set_button_text('Buy at the maker');
    $external->set_status('publish');
    $external->save();

    $grouped = new WC_Product_Grouped();
    $grouped->set_name('Fields tea set');
    $grouped->set_sku('MSS-F-GROUP');
    $grouped->set_status('publish');
    $grouped->set_children([$cup->get_id(), $saucer->get_id(), $spoon->get_id()]);
    $grouped->save();

    $variable = new WC_Product_Variable();
    $variable->set_name('Fields sized mug');
    $variable->set_sku('MSS-F-VAR');
    $variable->set_status('publish');
    $variable->set_attributes([mss_fields_global('pa_mss-size', ['s', 'l'], 0, true)]);
    $variable->set_default_attributes(['pa_mss-size' => 's']);
    $variable->save();

    $small = new WC_Product_Variation();
    $small->set_parent_id($variable->get_id());
    $small->set_sku('MSS-F-VAR-S');
    $small->set_attributes(['pa_mss-size' => 's']);
    $small->set_regular_price('20');
    $small->set_sale_price('12');
    $small->set_date_on_sale_from(MSS_FIELDS_SALE_FROM);
    $small->set_description('The small one.');
    $small->set_weight('0.3');
    $small->set_length('7');
    $small->set_height('9');
    $small->set_shipping_class_id($heavy);
    $small->set_tax_class('reduced-rate');
    $small->set_manage_stock(true);
    $small->set_stock_quantity(4);
    $small->set_low_stock_amount(2);
    $small->set_backorders('yes');
    $small->set_menu_order(1);
    $small->set_global_unique_id('4006381333931');
    $small->set_image_id(mss_fields_image('Fields small mug', 'A small mug', [30, 30, 200]));
    $small->save();

    $large = new WC_Product_Variation();
    $large->set_parent_id($variable->get_id());
    $large->set_sku('MSS-F-VAR-L');
    $large->set_attributes(['pa_mss-size' => 'l']);
    $large->set_regular_price('25');
    $large->set_status('private');
    $large->set_virtual(true);
    $large->set_menu_order(2);
    $large->save();
    WC_Product_Variable::sync($variable->get_id());
} elseif ($stage === 'sync') {
    // Twice: the second run must find everything the first one created.
    foreach ([1, 2] as $run) {
        foreach (['MSS-F-CUP', 'MSS-F-SAUCER', 'MSS-F-MAIN', 'MSS-F-EXT', 'MSS-F-GROUP', 'MSS-F-VAR'] as $sku) {
            mss_fields_sync($sku);
        }
    }
} elseif ($stage === 'verify-create') {
    $main = mss_fields_product('MSS-F-MAIN');
    mss_fields_same('simple', $main->get_type(), 'type');
    mss_fields_same('A mug with every field set.', $main->get_description(), 'description');
    mss_fields_same('20', $main->get_regular_price(), 'regular price');
    mss_fields_same('15', $main->get_sale_price('edit'), 'scheduled sale price');
    mss_fields_same(MSS_FIELDS_SALE_FROM, $main->get_date_on_sale_from()?->date('Y-m-d H:i:s'), 'sale start');
    mss_fields_same(MSS_FIELDS_SALE_TO, $main->get_date_on_sale_to()?->date('Y-m-d H:i:s'), 'sale end');
    mss_fields_same(10, $main->get_stock_quantity(), 'stock');
    mss_fields_same('notify', $main->get_backorders(), 'backorders');
    mss_fields_same(3, $main->get_low_stock_amount(), 'low stock threshold');
    mss_fields_same(true, $main->get_sold_individually(), 'sold individually');
    mss_fields_same(['1.5', '10', '5', '2'], [$main->get_weight(), $main->get_length(), $main->get_width(), $main->get_height()], 'weight and dimensions');
    mss_fields_same('reduced-rate', $main->get_tax_class(), 'tax class');
    mss_fields_same('mss-fields-heavy', $main->get_shipping_class(), 'shipping class');
    mss_fields_same('Thank you for buying the mug.', $main->get_purchase_note(), 'purchase note');
    mss_fields_same(7, $main->get_menu_order(), 'menu order');
    mss_fields_same(false, $main->get_reviews_allowed(), 'reviews allowed');
    mss_fields_same(MSS_FIELDS_GTIN, $main->get_global_unique_id(), 'GTIN');
    mss_fields_same(['mss-fields-mugs'], mss_fields_term_slugs($main->get_id(), 'product_cat'), 'categories');
    mss_fields_same(['mss-fields-gift'], mss_fields_term_slugs($main->get_id(), 'product_tag'), 'tags');

    // Brands: matched by slug, the missing child created under its parent.
    mss_fields_same(['acme-kids'], mss_fields_term_slugs($main->get_id(), 'product_brand'), 'brands');
    $kids = get_term_by('slug', 'acme-kids', 'product_brand');
    mss_fields_same('acme-group', get_term($kids->parent, 'product_brand')->slug, 'parent brand');
    $brand_slugs = get_terms(['taxonomy' => 'product_brand', 'hide_empty' => false, 'fields' => 'slugs']);
    mss_fields_same([], array_values(preg_grep('/^acme-(group|kids)-\d+$/', $brand_slugs)), 'duplicate brands');

    // Image with its title and alt text.
    $image = $main->get_image_id();
    mss_fields_check((bool) $image, 'Main image missing');
    mss_fields_same('A red mug on a table', get_post_meta($image, '_wp_attachment_image_alt', true), 'image alt');
    mss_fields_same('Fields red mug', get_the_title($image), 'image title');

    // Attributes: the global one stays global, in its position.
    $attributes = $main->get_attributes();
    mss_fields_same(['pa_mss-material', 'finish'], array_keys($attributes), 'attributes');
    mss_fields_check($attributes['pa_mss-material']->is_taxonomy(), 'Material became a custom attribute');
    mss_fields_same(['Clay'], wc_get_product_terms($main->get_id(), 'pa_mss-material', ['fields' => 'names']), 'material terms');
    mss_fields_same(['Matte'], $attributes['finish']->get_options(), 'custom attribute');
    mss_fields_same([0, 1], [$attributes['pa_mss-material']->get_position(), $attributes['finish']->get_position()], 'attribute positions');

    // Linked products by SKU; the spoon and the product without SKU are left out.
    mss_fields_same(['MSS-F-CUP', 'MSS-F-SAUCER'], mss_fields_skus($main->get_upsell_ids()), 'upsells');
    mss_fields_same(['MSS-F-SAUCER'], mss_fields_skus($main->get_cross_sell_ids()), 'cross-sells');
    mss_fields_check(!wc_get_product_id_by_sku('MSS-F-SPOON'), 'The spoon was never synced');

    $external = mss_fields_product('MSS-F-EXT');
    mss_fields_same('external', $external->get_type(), 'external type');
    mss_fields_same('https://maker.example/mug', $external->get_product_url(), 'external link');
    mss_fields_same('Buy at the maker', $external->get_button_text(), 'button text');

    $grouped = mss_fields_product('MSS-F-GROUP');
    mss_fields_same('grouped', $grouped->get_type(), 'grouped type');
    mss_fields_same(['MSS-F-CUP', 'MSS-F-SAUCER'], mss_fields_skus($grouped->get_children()), 'grouped products');

    // Variable product: the size attribute was created on this store as a global one.
    $size_attributes = array_filter(wc_get_attribute_taxonomies(), static fn($a) => str_starts_with($a->attribute_name, 'mss-size'));
    mss_fields_same(['mss-size'], array_values(array_map(static fn($a) => $a->attribute_name, $size_attributes)), 'created size attribute');
    $variable = mss_fields_product('MSS-F-VAR');
    mss_fields_same(['pa_mss-size'], array_keys($variable->get_attributes()), 'variable attributes');
    mss_fields_same(['pa_mss-size' => 's'], $variable->get_default_attributes(), 'default attributes');
    mss_fields_same(2, count($variable->get_children()), 'variation count');

    $small = mss_fields_product('MSS-F-VAR-S');
    mss_fields_same(['pa_mss-size' => 's'], $small->get_attributes(), 'small variation attribute');
    mss_fields_same('12', $small->get_sale_price('edit'), 'variation scheduled sale');
    mss_fields_same(MSS_FIELDS_SALE_FROM, $small->get_date_on_sale_from()?->date('Y-m-d H:i:s'), 'variation sale start');
    mss_fields_same('The small one.', $small->get_description(), 'variation description');
    mss_fields_same(['0.3', '7', '', '9'], [$small->get_weight('edit'), $small->get_length('edit'), $small->get_width('edit'), $small->get_height('edit')], 'variation weight and dimensions');
    mss_fields_same('mss-fields-heavy', get_term($small->get_shipping_class_id('edit'), 'product_shipping_class')->slug ?? '', 'variation shipping class');
    mss_fields_same('reduced-rate', $small->get_tax_class('edit'), 'variation tax class');
    mss_fields_same(2, $small->get_low_stock_amount('edit'), 'variation low stock threshold');
    mss_fields_same('yes', $small->get_backorders('edit'), 'variation backorders');
    mss_fields_same(1, $small->get_menu_order(), 'variation menu order');
    mss_fields_same('4006381333931', $small->get_global_unique_id('edit'), 'variation GTIN');
    mss_fields_check((bool) $small->get_image_id('edit'), 'Variation image missing');
    mss_fields_same('A small mug', get_post_meta($small->get_image_id('edit'), '_wp_attachment_image_alt', true), 'variation image alt');

    $large = mss_fields_product('MSS-F-VAR-L');
    mss_fields_same(['pa_mss-size' => 'l'], $large->get_attributes(), 'large variation attribute');
    mss_fields_same('private', $large->get_status(), 'disabled variation');
    mss_fields_same(true, $large->get_virtual(), 'virtual variation');
    mss_fields_same('', $large->get_weight('edit'), 'variation weight from the parent');
} elseif ($stage === 'clear') {
    $main = mss_fields_product('MSS-F-MAIN');
    $main->set_sale_price('');
    $main->set_date_on_sale_from('');
    $main->set_date_on_sale_to('');
    $main->set_low_stock_amount('');
    $main->set_sold_individually(false);
    $main->set_weight('');
    $main->set_length('');
    $main->set_width('');
    $main->set_height('');
    $main->set_shipping_class_id(0);
    $main->set_global_unique_id('');
    $main->set_tag_ids([]);
    $main->set_attributes([]);
    $main->set_upsell_ids([]);
    $main->set_cross_sell_ids([]);
    $main->set_virtual(true);
    $main->save();
    wp_set_object_terms($main->get_id(), [], 'product_brand');

    $small = mss_fields_product('MSS-F-VAR-S');
    $small->set_image_id(0);
    $small->set_weight('');
    $small->set_shipping_class_id(0);
    $small->set_low_stock_amount('');
    $small->save();

    $grouped = mss_fields_product('MSS-F-GROUP');
    $grouped->set_children([]);
    $grouped->save();

    foreach (['MSS-F-MAIN', 'MSS-F-VAR', 'MSS-F-GROUP'] as $sku) {
        mss_fields_sync($sku);
    }
} elseif ($stage === 'verify-clear') {
    $main = mss_fields_product('MSS-F-MAIN');
    mss_fields_same('', $main->get_sale_price('edit'), 'sale price cleared');
    mss_fields_same('', $main->get_low_stock_amount(), 'low stock threshold cleared');
    mss_fields_same(false, $main->get_sold_individually(), 'sold individually cleared');
    mss_fields_same(['', '', '', ''], [$main->get_weight(), $main->get_length(), $main->get_width(), $main->get_height()], 'weight and dimensions cleared');
    mss_fields_same(0, $main->get_shipping_class_id(), 'shipping class cleared');
    mss_fields_same('', $main->get_global_unique_id(), 'GTIN cleared');
    mss_fields_same([], mss_fields_term_slugs($main->get_id(), 'product_tag'), 'tags cleared');
    mss_fields_same([], $main->get_attributes(), 'attributes cleared');
    mss_fields_same([], mss_fields_term_slugs($main->get_id(), 'product_brand'), 'brands cleared');
    mss_fields_same([], $main->get_upsell_ids(), 'upsells cleared');
    mss_fields_same([], $main->get_cross_sell_ids(), 'cross-sells cleared');
    mss_fields_same(true, $main->get_virtual(), 'virtual ticked');
    mss_fields_same(['mss-fields-mugs'], mss_fields_term_slugs($main->get_id(), 'product_cat'), 'categories kept');

    $small = mss_fields_product('MSS-F-VAR-S');
    mss_fields_same(0, (int) $small->get_image_id('edit'), 'variation image cleared');
    mss_fields_same('', $small->get_weight('edit'), 'variation weight cleared');
    mss_fields_same(0, $small->get_shipping_class_id('edit'), 'variation shipping class cleared');
    mss_fields_same('', $small->get_low_stock_amount('edit'), 'variation low stock threshold cleared');

    mss_fields_same([], mss_fields_product('MSS-F-GROUP')->get_children(), 'grouped products cleared');
} else {
    throw new RuntimeException('Unknown stage: ' . $stage);
}

WP_CLI::success('product fields: ' . $stage);
