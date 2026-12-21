<?php
/**
 * A Swedish test shop: settings, a few products and orders to open. Run once by setup.sh.
 * The customers are made up.
 */

$options = [
    'woocommerce_default_country' => 'SE',
    'woocommerce_store_address' => 'Lagergatan 1',
    'woocommerce_store_city' => 'Stockholm',
    'woocommerce_store_postcode' => '11122',
    'woocommerce_currency' => 'SEK',
    'woocommerce_weight_unit' => 'kg',
    'woocommerce_dimension_unit' => 'cm',
    'woocommerce_coming_soon' => 'no',
    'woocommerce_onboarding_profile' => ['skipped' => true],
    'woocommerce_task_list_hidden' => 'yes',
];
foreach ($options as $name => $value) {
    update_option($name, $value);
}

// Order storage: HPOS (the default for new shops) or posts. Switched before any order exists.
$hpos = getenv('WOO_HPOS') === 'no' ? 'no' : 'yes';
update_option('woocommerce_custom_orders_table_enabled', $hpos);
update_option('woocommerce_custom_orders_table_data_sync_enabled', 'no');
WP_CLI::log("HPOS: $hpos");

// [name, sku, price, weight in kg ('' = the shop never entered one), virtual]
$products = [
    'tshirt' => ['T-shirt, svart', 'TS-BLK', '249', '0.2', false],
    'hoodie' => ['Hoodie, grå', 'HD-GRY', '599', '0.7', false],
    'chair' => ['Tältstol', 'CH-01', '749', '3.5', false],
    'poster' => ['Affisch 50x70', 'PS-5070', '299', '', false],
    'giftcard' => ['Presentkort', 'GC-500', '500', '', true],
];
$ids = [];
foreach ($products as $key => [$name, $sku, $price, $weight, $virtual]) {
    $product = new WC_Product_Simple();
    $product->set_name($name);
    $product->set_sku($sku);
    $product->set_regular_price($price);
    $product->set_weight($weight);
    $product->set_virtual($virtual);
    $product->set_status('publish');
    $ids[$key] = $product->save();
}

// [postal code, city, status, products]: each shows the widget doing something different.
$orders = [
    ['118 26', 'Stockholm', 'processing', ['tshirt' => 2, 'hoodie' => 1]],
    ['411 03', 'Göteborg', 'processing', ['chair' => 1]],
    ['211 19', 'Malmö', 'processing', ['poster' => 1]],          // No weight known.
    ['903 26', 'Umeå', 'on-hold', ['hoodie' => 2, 'tshirt' => 1]],
    ['981 31', 'Kiruna', 'processing', ['chair' => 2]],
    ['753 20', 'Uppsala', 'completed', ['tshirt' => 1]],          // Already sent: no widget.
    ['582 22', 'Linköping', 'processing', ['giftcard' => 1]],    // Nothing to send: no widget.
];
foreach ($orders as $n => [$postcode, $city, $status, $lines]) {
    $order = wc_create_order(['customer_id' => 0]);
    $address = [
        'first_name' => 'Test',
        'last_name' => 'Testsson',
        'address_1' => 'Testgatan ' . ($n + 1),
        'postcode' => $postcode,
        'city' => $city,
        'country' => 'SE',
    ];
    $order->set_address($address + ['email' => "test{$n}@example.com", 'phone' => '070-000 00 0' . $n], 'billing');
    $order->set_address($address, 'shipping');
    foreach ($lines as $key => $quantity) {
        $order->add_product(wc_get_product($ids[$key]), $quantity);
    }
    $order->calculate_totals();
    $order->set_status($status);
    $order->save();
}

WP_CLI::success(count($products) . ' products and ' . count($orders) . ' orders created.');
