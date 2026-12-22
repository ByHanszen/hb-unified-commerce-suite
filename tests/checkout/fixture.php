<?php
// wp eval-file in a disposable local WP installation only.
if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local' ||
    home_url() !== 'http://127.0.0.1:8951' || get_option('hb_ucs_shipping_fixture')) {
    throw new RuntimeException('Use a clean disposable localhost installation on port 8951.');
}
update_option('hb_ucs_shipping_fixture', true);
$main = get_option('hb_ucs_settings', []);
$main['modules']['checkout_guard'] = true;
update_option('hb_ucs_settings', $main);
update_option('hb_ucs_shipping_guard', ['mode'=>'active']);
update_option('woocommerce_default_country','NL');
update_option('woocommerce_currency','EUR');
update_option('woocommerce_allowed_countries','all');
update_option('woocommerce_ship_to_countries','');
update_option('woocommerce_store_postcode','3274 AC');
update_option('woocommerce_store_city','Heinenoord');
update_option('woocommerce_shipping_cost_requires_address','no');
update_option('woocommerce_coming_soon','no');
update_option('woocommerce_enable_guest_checkout','yes');
update_option('woocommerce_bacs_settings',['enabled'=>'yes','title'=>'Offline']);
$zone = new WC_Shipping_Zone();
$zone->set_zone_name('Netherlands');
$zone->add_location('NL','country');
$zone->save();
foreach (['flat_rate','local_pickup','free_shipping'] as $type) {
    $id = $zone->add_shipping_method($type);
    $keys[$type] = "$type:$id";
    update_option("woocommerce_{$type}_{$id}_settings", ['enabled'=>'yes','title'=>$type,
        'cost'=>$type==='flat_rate'?'5.95':'0','requires'=>'min_amount','min_amount'=>'60']);
}
$product = new WC_Product_Simple();
$product->set_name('Local test');
$product->set_regular_price('30');
$product->set_status('publish');
$block = wc_get_page_id('checkout');
$classic = wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Classic','post_content'=>'[woocommerce_checkout]']);
echo implode(' ', [$product->save(), $classic, $block, $keys['flat_rate'], $keys['local_pickup']]) . PHP_EOL;
