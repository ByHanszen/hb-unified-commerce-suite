<?php
namespace HB\UCS\Modules\CheckoutGuard;

defined('ABSPATH') || exit;

final class Cache {
    public static function init(array $s): void {
        if ($s['cache']) {
            add_action('template_redirect', static function () {
                if (is_cart() || is_checkout()) self::dynamic();
            }, -10);
            add_action('init', static function () {
                if (isset($_GET['wc-ajax'])) self::dynamic();
            }, 1);
            add_filter('rest_post_dispatch', static function ($response, $server, $request) {
                if (preg_match('~^/wc/store/(?:v[0-9]+/)?(?:cart|checkout|batch)(?:/|$)~', $request->get_route())) {
                    do_action('litespeed_control_set_nocache', 'HB WooCommerce Store API');
                    $response->header('Cache-Control', 'private, no-store, no-cache, must-revalidate');
                }
                return $response;
            }, 99, 3);
        }
        if ($s['no_optimize']) {
            add_action('wp', static function () {
                if ((is_cart() || is_checkout()) && !defined('LITESPEED_NO_OPTM')) define('LITESPEED_NO_OPTM', true);
            }, 1);
        }
        if ($s['scripts']) {
            foreach (['litespeed_optm_js_defer_exc', 'litespeed_optm_gm_js_exc', 'litespeed_optimize_js_excludes'] as $hook) {
                add_filter($hook, [self::class, 'exclude']);
            }
        }
    }

    private static function dynamic(): void {
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        do_action('litespeed_control_set_nocache', 'HB WooCommerce');
        if (!headers_sent()) nocache_headers();
    }

    public static function exclude($list): array {
        // LiteSpeed can build its list before the main query is ready.
        if (did_action('wp') && !is_checkout() && !is_cart()) return (array) $list;
        $files = ['hb-ucs-guard', 'hb-ucs-qls.js', 'wc_checkout_params', 'hbUcsShipping',
            'woocommerce/assets/js/frontend/checkout', 'woocommerce/assets/js/frontend/cart.',
            'woocommerce/assets/js/frontend/country-select', 'woocommerce/assets/js/frontend/address-i18n',
            'woocommerce/assets/client/blocks/checkout-', 'woocommerce/assets/client/blocks/wc-blocks-data',
            'qlsgroup-woocommerce-service-points/'];
        if (did_action('wp') && (is_checkout() || is_cart())) {
            $files = array_merge($files, ['jquery/jquery.', 'jquery/jquery-migrate.', 'jquery-blockui', 'selectWoo', 'js-cookie']);
        }
        return array_values(array_unique(array_merge((array) $list, $files)));
    }
}
