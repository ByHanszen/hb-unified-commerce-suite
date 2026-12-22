<?php
/** Disposable local WordPress only. Run separately with off, monitor and active. */
if (PHP_SAPI !== 'cli') exit;
use HB\UCS\Modules\CheckoutGuard\{Settings,Module,Policy,Admin,History};
$mode = $argv[1] ?? '';
if (!in_array($mode, ['off', 'monitor', 'active'], true)) exit(2);
$GLOBALS['wp_filter']['pre_option_hb_ucs_settings'][1][] = [
    'function'=>static fn()=>['modules'=>['checkout_guard'=>$mode !== 'off']], 'accepted_args'=>0,
];
$GLOBALS['wp_filter']['pre_option_hb_ucs_shipping_guard'][1][] = [
    'function'=>static fn()=>['mode'=>$mode, 'debug'=>true, 'days'=>1], 'accepted_args'=>0,
];
require dirname(__DIR__, 5) . '/wp-load.php';
if (wp_get_environment_type() !== 'local') exit(2);
require_once ABSPATH . 'wp-admin/includes/template.php';
function guard_ok($test, $key) {
    if (!$test) { fwrite(STDERR, 'Failed '. $key . PHP_EOL); exit(1); }
    ++$GLOBALS['checks'];
}
function find_module($hook) {
    foreach (($GLOBALS['wp_filter'][$hook]->callbacks ?? []) as $callbacks) {
        foreach ($callbacks as $callback) {
            $fn = $callback['function'];
            if (is_array($fn) && $fn[0] instanceof Module) return $fn[0];
        }
    }
}
$checks = 0;
wp_set_current_user(1);
$admin = new Admin();
foreach ([false, true] as $diag) {
    if ($diag) $_GET['diagnose'] = '1';
    ob_start();
    $admin->render();
    $html = ob_get_clean();
    guard_ok(str_contains($html, $diag ? 'Checkout controleren' : 'guard[mode]'), 'admin page');
    if (!$diag) foreach (Settings::FLAGS as $key => $_) guard_ok(str_contains($html, "guard[$key]"), $key);
}
wp_set_current_user(0);
ob_start();
$admin->render();
guard_ok(ob_get_clean() === '', 'capability');
$m = find_module('woocommerce_after_checkout_validation');
guard_ok((bool) $m === ($mode !== 'off'), 'classic hook');
guard_ok((bool) find_module('woocommerce_store_api_checkout_update_order_from_request') === ($mode !== 'off'), 'Store API hook');
guard_ok((bool) find_module('wp_enqueue_scripts') === ($mode === 'active'), 'scripts');
guard_ok((bool) find_module('woocommerce_shipping_chosen_method') === ($mode === 'active'), 'selection hook');
if (!$m) {
    echo "$mode - $checks checks passed\n";
    exit;
}
if (!WC()->cart) wc_load_cart();
$cart = WC()->cart;
$session = WC()->session;
History::clear();
add_filter('woocommerce_cart_needs_shipping', '__return_true');
add_filter('woocommerce_shipping_debug_mode', '__return_true');
add_filter('pre_option_woocommerce_shipping_debug_mode', fn()=>'yes');
$amount = 5.95;
add_filter('woocommerce_package_rates', function($rates, $package) use (&$amount) {
    $id = $package['test_index'];
    return $id ? ['flat_rate:8'=>new WC_Shipping_Rate('flat_rate:8','PostNL',$amount,[],'flat_rate',8), 'local_pickup:3'=>new WC_Shipping_Rate('local_pickup:3','Pickup',0,[],'local_pickup',3)]
        : ['local_pickup:3'=>new WC_Shipping_Rate('local_pickup:3','Pickup',0,[],'local_pickup',3)];
}, PHP_INT_MAX, 2);
$packages = [];
foreach ([0,1] as $index) {
    $packages[] = ['test_index'=>$index,'contents'=>[], 'contents_cost'=>30, 'applied_coupons'=>[],
        'destination'=>['country'=>'NL','postcode'=>'3011 AA','city'=>'Rotterdam','state'=>'','address'=>'Teststraat 1','address_1'=>'Teststraat 1','address_2'=>'']];
}
WC()->shipping()->calculate_shipping($packages);
$chosen = ['local_pickup:3','flat_rate:8'];
$session->set('chosen_shipping_methods',$chosen);
$s = Settings::read();
$packs = Policy::snapshot($s);
guard_ok(count($packs)===2 && $packs[0]['rates'][$chosen[0]]['check'], 'sole pickup');
$s['sole'] = false;
guard_ok(!Policy::snapshot($s)[0]['rates'][$chosen[0]]['check'], 'sole toggle');
ob_start();
$m->render();
$html = ob_get_clean();
guard_ok(str_contains($html,'data-hb-rates') === ($mode==='active'), 'render mode');
$check = function($proof, $ids) use ($m) {
    $_POST['hb_ucs_shipping'] = wp_slash(wp_json_encode($proof));
    $errors = new WP_Error();
    $m->classic(['shipping_method'=>$ids], $errors);
    return !$errors->has_errors();
};
guard_ok($check([], $chosen) === ($mode==='monitor'), 'unconfirmed pickup');
$proof = [];
foreach ($chosen as $i=>$id) $proof[$i]=['id'=>$id, 'pickup'=>!$i, 'explicit'=>true, 'token'=>$packs[$i]['rates'][$id]['token']];
guard_ok($check([$proof[0]], $chosen) === ($mode==='monitor'), 'missing second package');
guard_ok($check($proof, array_reverse($chosen)) === ($mode==='monitor'), 'wrong package');
guard_ok($check($proof, $chosen), 'valid');
guard_ok($session->get('chosen_shipping_methods')===$chosen, 'untouched Woo state');
if ($mode==='active') {
    $m->observe(http_build_query(['hb_ucs_shipping'=>wp_json_encode($proof)]));
    guard_ok(count($session->get('hb_ucs_guard_confirmed'))===2, 'session');
    $mismatch = new WC_Order();
    try { $m->save($mismatch); throw new RuntimeException('No protection against changed lines'); }
    catch (Exception $e) { guard_ok($e->getMessage()===$s['invalid'], 'late change'); }
}
$amount = 8.95;
WC()->shipping()->calculate_shipping($packages);
guard_ok($check($proof, $chosen) === ($mode==='monitor'), 'price change');
guard_ok(!str_contains(wp_json_encode(History::recent($s)), '3011'), 'privacy');
guard_ok(count(History::recent($s))>0, 'debug');
History::clear();
delete_transient('hb_ucs_shipping_events');
echo "$mode - $checks checks passed\n";
