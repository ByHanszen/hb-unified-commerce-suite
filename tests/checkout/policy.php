<?php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
use HB\UCS\Modules\CheckoutGuard\{Settings,Policy,Cache};
foreach (['Settings', 'Policy', 'Cache'] as $name) require __DIR__ . '/../../src/Modules/CheckoutGuard/' . $name . '.php';

function wc_format_decimal($cost, $decimals) { return number_format($cost, $decimals, '.', ''); }
function wc_get_price_decimals() { return 2; }
function sanitize_text_field($str) { return trim(strip_tags((string) $str)); }
function did_action($action) { return 1; }
function is_checkout() { return true; }
function check_guard($ok, $case) {
    if (!$ok) throw new RuntimeException($case);
    ++$GLOBALS['checks'];
}
class TestShippingRate {
    public function __construct(private string $type, private float $cost, private array $tax = []) {}
    public function get_method_id() {return $this->type;}
    public function get_cost() {return $this->cost;}
    public function get_taxes() {return $this->tax;}
}
$checks = 0;
$s = Settings::defaults();
check_guard($s['mode']==='monitor', 'monitor on first start');
foreach (Settings::FLAGS as $key => $_) {
    $in = ['pickup_ids' => ['local_pickup'], 'mode'=>'active', $key => '1'];
    check_guard(Settings::sanitize($in)[$key] && !Settings::sanitize([])[$key], $key);
}
check_guard(Settings::sanitize(['mode'=>'error', 'days'=>80])['mode']==='monitor', 'safe mode');
check_guard(Settings::sanitize(['days'=>80])['days']===30, 'retention');
check_guard(Settings::sanitize(['only'=>'<b>test</b>'])['only']==='test', 'plain text');
check_guard(Settings::pickup($s,'local_pickup:17','local_pickup'), 'method family');
check_guard(!Settings::pickup($s,'qlssp','qlssp'), 'free service');
check_guard(!Settings::pickup($s,'qlssp:7','qlssp'), 'paid service');
foreach ([['local_pickup:1','free_shipping:2'],['flat_rate:3','local_pickup:1'],['qlssp:20','free_shipping:2'],['flat_rate:1','qlssp'],['x','x'],['bad key','ok']] as [$from,$to]) {
    try { Settings::sanitize(['from'=>[$from],'to'=>[$to]]); throw new RuntimeException('unsafe pair'); }
    catch (InvalidArgumentException $expected) { $checks++; }
}
$s['pairs_enabled'] = true;
$s['pairs'] = ['flat_rate:1'=>'free_shipping:2', 'qlssp:20'=>'qlssp'];
$home = new TestShippingRate('flat_rate', 5, [0.95]);
$free = new TestShippingRate('free_shipping', 0);
$rates = ['flat_rate:1'=>$home, 'free_shipping:2'=>$free];
check_guard(Policy::amount($home)==='5.95', 'inclusive tax');
check_guard(Policy::prefer($s,'local_pickup:3',$rates,'flat_rate:1')==='flat_rate:1','keep existing');
unset($rates['flat_rate:1']);
check_guard(Policy::prefer($s,'local_pickup:3',$rates,'flat_rate:1')==='free_shipping:2','exact free mapping');
check_guard(Policy::prefer($s,'default',[],'flat_rate:1')==='default','no invented rate');
check_guard(Policy::prefer($s,'default',['free_shipping:2'=>$home],'flat_rate:1')==='default','target charges');
check_guard(Policy::prefer($s,'default',['qlssp'=>new TestShippingRate('qlssp',0)],'qlssp:20')==='qlssp','free QLS');
$id = 'local_pickup:3';
$pack = ['selected'=>$id, 'rates'=>[$id=>['token'=>'test','check'=>true]]];
$proof = ['id'=>$id,'token'=>'test','explicit'=>true,'pickup'=>true];
check_guard(Policy::assess($s,$pack,$id,$proof)==='', 'valid pickup');
foreach ([null,[],['pickup'=>false],['explicit'=>false],['token'=>'stale'],['id'=>'other'],['token'=>[]],['pickup'=>'1']] as $bad) {
    if ($bad) $bad += $proof;
    check_guard(Policy::assess($s,$pack,$id,$bad)!=='','bad confirmation');
}
check_guard(Policy::assess($s,$pack,'flat_rate:7',$proof)!=='','session differs from posted');
check_guard(Policy::assess($s,['selected'=>'gone','rates'=>[]],'gone',$proof)!=='','removed');
$excluded = Cache::exclude(['existing']);
foreach (['existing','jquery/jquery.','hb-ucs-guard','hb-ucs-qls.js','woocommerce/assets/js/frontend/checkout'] as $file)
    check_guard(in_array($file,$excluded,true), 'script '.$file);
check_guard($excluded===Cache::exclude($excluded),'exclusions idempotent');
$handles = Cache::handles([
    'wc-checkout'=>(object)['deps'=>['jquery'], 'src'=>'wc.js'],
    'jquery'=>(object)['deps'=>['jquery-core'], 'src'=>''],
    'jquery-core'=>(object)['deps'=>['jquery'], 'src'=>'jquery.js'],
    'external'=>(object)['deps'=>[], 'src'=>'/qlsgroup-woocommerce-service-points/main.js'],
    'other'=>(object)['deps'=>[], 'src'=>'other.js'],
]);
check_guard(isset($handles['jquery-core'], $handles['external']) && !isset($handles['other']), 'bounded dependency traversal');
echo "Checkout guard: $checks checks passed\n";
