<?php
// =============================
// src/Core/Kernel.php
// =============================
namespace HB\UCS\Core;

if (!defined('ABSPATH')) exit;

class Kernel {
    public function boot(): void {
        // Init settings/admin UI
        (new Settings())->init();

        if (is_admin()) {
            (new \HB\UCS\Modules\CheckoutGuard\Admin())->init();
        }

        // Modules toggles
        $settings = get_option('hb_ucs_settings', []);
        $mods = $settings['modules'] ?? [];

        if (!empty($mods['checkout_guard']) && class_exists('WooCommerce')) {
            (new \HB\UCS\Modules\CheckoutGuard\Module())->init();
        }

        if (!empty($mods['invoice_email']) && class_exists('HB\\UCS\\Modules\\Customers\\InvoiceEmailModule')) {
            (new \HB\UCS\Modules\Customers\InvoiceEmailModule())->init();
        }
        if (!empty($mods['qls']) && class_exists('HB\\UCS\\Modules\\QLS\\QLSModule')) {
            (new \HB\UCS\Modules\QLS\QLSModule())->init();
        }
        if (!empty($mods['b2b']) && class_exists('HB\\UCS\\Modules\\B2B\\B2BModule')) {
            (new \HB\UCS\Modules\B2B\B2BModule())->init();
        }
        if (!empty($mods['roles']) && class_exists('HB\\UCS\\Modules\\Roles\\RolesModule')) {
            (new \HB\UCS\Modules\Roles\RolesModule())->init();
        }

        if (!empty($mods['bundles']) && class_exists('HB\\UCS\\Modules\\Bundles\\BundlesModule')) {
            (new \HB\UCS\Modules\Bundles\BundlesModule())->init();
        }

        if (!empty($mods['subscriptions']) && class_exists('HB\\UCS\\Modules\\Subscriptions\\SubscriptionsModule')) {
            (new \HB\UCS\Modules\Subscriptions\SubscriptionsModule())->init();
        }

        if (!empty($mods['order_overview_status']) && class_exists('HB\\UCS\\Modules\\OrderOverviewStatus\\OrderOverviewStatusModule')) {
            (new \HB\UCS\Modules\OrderOverviewStatus\OrderOverviewStatusModule())->init();
        }

        if (!empty($mods['customer_order_note']) && class_exists('HB\\UCS\\Modules\\CustomerOrderNote\\CustomerOrderNoteModule')) {
            (new \HB\UCS\Modules\CustomerOrderNote\CustomerOrderNoteModule())->init();
        }

        if (!empty($mods['returns']) && class_exists('HB\\UCS\\Modules\\Returns\\ReturnsModule')) {
            (new \HB\UCS\Modules\Returns\ReturnsModule())->init();
        }

        if (!empty($mods['product_pages']) && class_exists('HB\\UCS\\Modules\\ProductPages\\ProductPagesModule')) {
            (new \HB\UCS\Modules\ProductPages\ProductPagesModule())->init();
        }

        if (!empty($mods['product_search']) && class_exists('HB\\UCS\\Modules\\ProductSearch\\ProductSearchModule')) {
            (new \HB\UCS\Modules\ProductSearch\ProductSearchModule())->init();
        }
    }
}
