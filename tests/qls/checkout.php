<?php
// Standalone hook contract for the classic QLS 1.3 checkout. Run with php tests/qls/checkout.php.
if (!in_array(PHP_SAPI, ['cli', 'wasm'], true)) exit;
if (!defined('ABSPATH')) define('ABSPATH', __DIR__);
define('HB_UCS_VERSION', 'test');
require_once dirname(__DIR__, 2) . '/src/Modules/QLS/QLSModule.php';

class WooCommerce {}
class WC_Shipping_Zones {
    public static function get_shipping_method($instance) {
        return new class($instance) {
            public function __construct(private int $instance) {}
            public function get_option($key) {
                check($key === 'qls_company_id', 'wrong setting');
                return 'company-"&' . $this->instance;
            }
        };
    }
}
class TestRate {
    public function __construct(private string $id, private int $instance) {}
    public function get_method_id() { return $this->id; }
    public function get_instance_id() { return $this->instance; }
    public function get_id() { return $this->id . ':' . $this->instance; }
}
function check($ok, $name) { if (!$ok) throw new RuntimeException($name); }
function get_option($name, $default = []) { return $GLOBALS['plugins']; }
function is_multisite() { return false; }
function is_cart() { return $GLOBALS['page'] === 'cart'; }
function is_checkout() { return in_array($GLOBALS['page'], ['checkout', 'endpoint', 'block'], true); }
function is_wc_endpoint_url() { return $GLOBALS['page'] === 'endpoint'; }
function has_block($block) { return $GLOBALS['page'] === 'block'; }
function add_action($name, $fn, $priority = 10, $args = 1) { $GLOBALS['hooks'][$name] = $fn; }
function add_filter(...$args) { add_action(...$args); }
function remove_action($name, $fn) {
    if (($GLOBALS['hooks'][$name] ?? null) !== $fn) return false;
    unset($GLOBALS['hooks'][$name]);
    return true;
}
function plugin_dir_url($file) { return dirname($file) . '/'; }
function wp_enqueue_script(...$args) { $GLOBALS['scripts'][] = $args; }
function wp_enqueue_style(...$args) { $GLOBALS['styles'][] = $args; }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES); }
function esc_html_e($value, $domain) { echo esc_attr($value); }

$vendor = 'qls_servicepoint_checkout_company_id';
$rateHook = 'woocommerce_after_shipping_rate';
$plugins = [];
$hooks = [];
$module = new HB\UCS\Modules\QLS\QLSModule();
$module->init();
check(!isset($hooks['wp']), 'inactive QLS plugin');
$plugins = ['qlsgroup-woocommerce-service-points-123/qls-servicepoint.php'];
foreach (['cart', 'block', 'endpoint', 'other', 'checkout', 'ajax'] as $page) {
    $hooks = [$rateHook => $vendor, 'woocommerce_checkout_process' => 'vendor_validation'];
    $module->init();
    $hooks['wp']();
    if ($page === 'ajax') $hooks['woocommerce_checkout_update_order_review']();
    check($hooks['woocommerce_checkout_process'] === 'vendor_validation', 'preserve vendor validation');
    check(isset($hooks['wp_enqueue_scripts']) === ($page === 'checkout'), 'asset scope ' . $page);
    if ($page === 'cart') {
        check(!isset($hooks[$rateHook]), 'cart must not load observer');
    } elseif (in_array($page, ['checkout', 'ajax'], true)) {
        if ($page === 'checkout') {
            $hooks['wp_enqueue_scripts']();
            check(count($scripts) === 1 && $scripts[0][4] === false, 'early checkout script without rate');
            check(str_ends_with($scripts[0][1], '/assets/hb-ucs-qls.js'), 'local script');
            check($hooks['litespeed_optm_js_defer_exc'](['existing']) === ['existing', 'hb-ucs-qls.js'], 'defer exclusions');
        }
        foreach ([20, 21] as $id) {
            ob_start();
            $hooks[$rateHook](new TestRate('flat_rate', 1), 0);
            check(ob_get_clean() === '', 'non-QLS rate');
            ob_start();
            $hooks[$rateHook](new TestRate('qlssp', $id), 0);
            $html = ob_get_clean();
            check(str_contains($html, 'data-company="company-&quot;&amp;' . $id . '"'), 'escaped instance setting');
            check(str_contains($html, 'data-rate="qlssp:' . $id . '"'), 'rate identity');
            check(substr_count($html, 'type="button"') === 1, 'one non-submit button');
            check(str_contains($html, 'class="hb-qls-select" hidden'), 'use theme styling without WooCommerce button classes');
        }
    } else {
        check($hooks[$rateHook] === $vendor, 'preserve other pages');
    }
}
if (($argv[1] ?? '') === '--render') {
    // Let the browser test exercise the markup from the real PHP renderer.
    $module->render_servicepoint_rate(new TestRate('qlssp', 21), 0);
} else {
    echo "QLS checkout hook checks passed.\n";
}
