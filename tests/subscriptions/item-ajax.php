<?php
/** Run in a disposable WordPress install. Exercise the real admin AJAX hooks and order cache. */
if (PHP_SAPI !== 'cli') exit;

use Automattic\WooCommerce\Caches\OrderCache;
use HB\UCS\Modules\B2B\Support\Context;
use HB\UCS\Modules\Subscriptions\Domain\SubscriptionRepository;
use HB\UCS\Modules\Subscriptions\Orders\HB_UCS_Subscription_Order;
use HB\UCS\Modules\Subscriptions\OrderTypes\SubscriptionOrderType;

define('WP_ADMIN', true);
define('DOING_AJAX', true);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = $_REQUEST = ['action' => 'woocommerce_add_order_item'];

$hpos = getenv('HB_UCS_TEST_HPOS') === 'no' ? 'no' : 'yes';
foreach ([
    'hb_ucs_settings' => ['modules' => ['b2b' => true, 'subscriptions' => true]],
    'woocommerce_custom_orders_table_enabled' => $hpos,
    'woocommerce_custom_orders_table_data_sync_enabled' => 'no',
    'woocommerce_hpos_datastore_caching_enabled' => 'no',
] as $name => $value) {
    $GLOBALS['wp_filter']['pre_option_' . $name][10][] = [
        'function' => static fn() => $value, 'accepted_args' => 0,
    ];
}

function check_ajax_fixture($ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

// Queue the cache read after plugin bootstrap but before B2B's priority-1 lookup.
// Redis deserializes on first access, then serves that same object within the request.
$GLOBALS['wp_filter']['init'][4][] = ['accepted_args' => 0, 'function' => static function () use ($hpos) {
    add_action('woocommerce_after_register_post_type', static function () use ($hpos) {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        register_shutdown_function(static function () use ($wpdb) { $wpdb->query('ROLLBACK'); });
        $wpdb->insert($wpdb->posts, [
            'post_type' => SubscriptionOrderType::TYPE, 'post_status' => 'wc-processing',
            'post_title' => 'Subscription fixture', 'post_content' => '', 'post_excerpt' => '',
            'post_content_filtered' => '', 'to_ping' => '', 'pinged' => '',
            'post_date' => current_time('mysql'), 'post_date_gmt' => current_time('mysql', true),
        ]);
        $id = (int) $wpdb->insert_id;
        check_ajax_fixture($id > 0, 'Unable to create subscription fixture');
        $_POST['order_id'] = $_REQUEST['order_id'] = $id;
        update_post_meta($id, '_customer_user', 12345);
        update_post_meta($id, SubscriptionRepository::LEGACY_NEXT_PAYMENT_META, 1900000000);
        update_post_meta($id, SubscriptionRepository::LEGACY_MOLLIE_MANDATE_ID_META, 'test-mandate');
        update_post_meta($id, SubscriptionRepository::LEGACY_LAST_PAYMENT_ID_META, 'test-payment');
        update_post_meta($id, '_hb_ucs_subscription_status', 'active');
        update_post_meta($id, SubscriptionOrderType::STORAGE_VERSION_META, SubscriptionOrderType::PHASE2_STORAGE_VERSION);
        if ($hpos === 'yes') {
            $subscription = new HB_UCS_Subscription_Order();
            $subscription->set_id($id);
            $restored = unserialize(serialize($subscription));
            wc_get_container()->get(OrderCache::class)->set($restored, $id);
        }
    }, 0);
}];

require dirname(__DIR__, 5) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';

$id = (int) $_REQUEST['order_id'];
$order = wc_get_order($id);
check_ajax_fixture($order instanceof HB_UCS_Subscription_Order && $order->get_id() === $id, 'Cached subscription lost its ID during AJAX bootstrap');
check_ajax_fixture(Context::get_effective_user_id() === 12345, 'B2B did not load the subscription customer');
check_ajax_fixture(!$order->is_editable(), 'Anonymous request must not unlock an active subscription');
$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) $admin[0]);
check_ajax_fixture($order->is_editable(), 'Administrator cannot edit active subscription');
$ordinary = new WC_Order();
$ordinary->set_status('processing');
check_ajax_fixture(!$ordinary->is_editable(), 'Processing shop orders must remain locked');

class SubscriptionAjaxFinished extends Error {}
$intercept = static fn() => static function () { throw new SubscriptionAjaxFinished(); };
$ajax = static function (string $action, array $params) use ($id, $intercept): array {
    $_POST = $_REQUEST = ['action' => $action, 'order_id' => $id, 'security' => wp_create_nonce('order-item')] + $params;
    add_filter('wp_die_ajax_handler', $intercept);
    ob_start();
    try {
        do_action('wp_ajax_' . $action);
    } catch (SubscriptionAjaxFinished $done) {
        $response = json_decode(ob_get_clean(), true);
        check_ajax_fixture(!empty($response['success']), $action . ' failed: ' . ($response['data']['error'] ?? 'no JSON success'));
        return $response['data'];
    } finally {
        remove_filter('wp_die_ajax_handler', $intercept);
    }
    throw new RuntimeException('Missing AJAX response for ' . $action);
};

$product = new WC_Product_Simple();
$product->set_name('Subscription test coffee');
$product->set_regular_price('10');
$product->set_manage_stock(true);
$product->set_stock_quantity(50);
$product->save();
$snapshot = static fn() => get_post_meta($id, SubscriptionRepository::LEGACY_ITEMS_META, true);
$result = $ajax('woocommerce_add_order_item', ['data' => [['id' => $product->get_id(), 'qty' => 1]]]);
check_ajax_fixture(str_contains($result['html'], 'Subscription test coffee'), 'Product missing from returned HTML');
$lines = (new HB_UCS_Subscription_Order($id))->get_items();
check_ajax_fixture(count($lines) === 1 && count($snapshot()) === 1, 'Addition not synchronized');
$itemId = array_key_first($lines);
$ajax('woocommerce_save_order_items', ['items' => http_build_query([
    'order_item_id' => [$itemId], 'order_item_qty' => [$itemId => 2],
    'line_total' => [$itemId => 20], 'line_subtotal' => [$itemId => 20],
])]);
check_ajax_fixture((int) $snapshot()[0]['qty'] === 2, 'Quantity change not synchronized');
check_ajax_fixture((int) wc_get_product($product->get_id())->get_stock_quantity() === 50, 'Template changed stock');
$ajax('woocommerce_remove_order_item', ['order_item_ids' => [$itemId]]);
$fresh = new HB_UCS_Subscription_Order($id);
check_ajax_fixture(!$fresh->get_items() && !$snapshot(), 'Deleted product returned in renewal data');
check_ajax_fixture($fresh->get_subscription_status() === 'active' && $fresh->has_status('processing'), 'Status changed');
check_ajax_fixture((int) get_post_meta($id, SubscriptionRepository::LEGACY_NEXT_PAYMENT_META, true) === 1900000000, 'Next payment date changed');
check_ajax_fixture(get_post_meta($id, SubscriptionRepository::LEGACY_MOLLIE_MANDATE_ID_META, true) === 'test-mandate', 'Mandate changed');
check_ajax_fixture(get_post_meta($id, SubscriptionRepository::LEGACY_LAST_PAYMENT_ID_META, true) === 'test-payment', 'Payment reference changed');
echo "PASS: subscription product AJAX, HPOS=$hpos\n";
