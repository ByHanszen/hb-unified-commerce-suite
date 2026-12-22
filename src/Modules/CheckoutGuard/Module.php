<?php
namespace HB\UCS\Modules\CheckoutGuard;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;

defined('ABSPATH') || exit;

final class Module {
    private array $s;
    private bool $active;
    private bool $classicValidated = false;
    private array $expectedLines = [];

    public function init(): void {
        $this->s = Settings::read();
        $this->active = $this->s['mode'] === 'active';
        if (!$this->s['classic'] && !$this->s['blocks']) return;
        if ($this->active) {
            Cache::init($this->s);
            add_action('wp_enqueue_scripts', [$this, 'assets'], 30);
            add_filter('woocommerce_shipping_chosen_method', [$this, 'prefer'], 20, 3);
        }
        if ($this->s['classic']) {
            add_action('woocommerce_review_order_after_shipping', [$this, 'render']);
            add_action('woocommerce_checkout_update_order_review', [$this, 'observe']);
            add_action('woocommerce_after_checkout_validation', [$this, 'classic'], 99, 2);
            add_action('woocommerce_checkout_create_order', [$this, 'save'], 99);
        }
        if ($this->s['blocks']) {
            if (did_action('woocommerce_blocks_loaded')) $this->schema();
            else add_action('woocommerce_blocks_loaded', [$this, 'schema']);
            add_action('woocommerce_store_api_checkout_update_order_from_request', [$this, 'block'], 99, 2);
        }
        add_action('woocommerce_cart_emptied', [History::class, 'clear']);
    }

    public function assets(): void {
        if (!is_checkout() || is_wc_endpoint_url() || !WC()->cart || !WC()->cart->needs_shipping()) return;
        $block = has_block('woocommerce/checkout');
        if (!$this->s[$block ? 'blocks' : 'classic']) return;
        $deps = $block ? ['wc-blocks-checkout', 'wc-blocks-data-store', 'wp-element', 'wp-plugins', 'wp-data'] : ['jquery', 'wc-checkout'];
        $base = plugin_dir_url(__FILE__) . 'assets/';
        wp_enqueue_script('hb-ucs-guard', $base . 'hb-ucs-guard.js', $deps, HB_UCS_VERSION, true);
        $config = array_diff_key($this->s, array_flip(['debug', 'days', 'delete', 'history', 'pickup_ids']));
        if (!$config['location']) {
            $config['location'] = implode(', ', array_filter([get_option('woocommerce_store_address'),
                get_option('woocommerce_store_address_2'), get_option('woocommerce_store_postcode'), get_option('woocommerce_store_city')]));
        }
        $config['block'] = $block;
        $config['priceFormat'] = get_woocommerce_currency();
        wp_localize_script('hb-ucs-guard', 'hbUcsShipping', ['config' => wp_json_encode($config)]);
        wp_enqueue_style('hb-ucs-guard', $base . 'guard.css', [], HB_UCS_VERSION);
    }

    public function prefer($default, $rates, $previous) {
        if (!WC()->cart || is_admin() || wp_doing_cron()) return $default;
        if (defined('REST_REQUEST') && REST_REQUEST) {
            if (!$this->s['blocks'] || WC()->cart->cart_context !== 'store-api') return $default;
        } elseif (!$this->s['classic'] || !(is_checkout() || (defined('WOOCOMMERCE_CHECKOUT') && WOOCOMMERCE_CHECKOUT))
            || is_wc_endpoint_url()) return $default;
        return Policy::prefer($this->s, $default, $rates, $previous);
    }

    private function packages(): array {
        $packs = Policy::snapshot($this->s);
        foreach ($packs as $pack) {
            $rate = $pack['rates'][$pack['selected']] ?? [];
            History::record($this->s, 'Aangeboden', $pack['index'], $rate);
        }
        return $packs;
    }

    public function render(): void {
        $packs = $this->packages();
        if (!$this->active || !$packs) return;
        $offers = [];
        foreach ($packs as $pack) {
            $offers[$pack['index']] = ['scope' => $pack['scope'], 'rates' => $pack['rates']];
        }
        WC()->session->set('hb_ucs_guard_offers', $offers);
        echo '<tr class="hb-ucs-shipping"><td colspan="2"><div class="hb-ucs-panel" data-hb-rates="' .
            esc_attr(wp_json_encode($packs)) . '">';
        if ($this->s['health']) echo '<noscript>' . esc_html($this->s['loading']) . '</noscript>';
        echo '</div></td></tr>';
    }

    public function schema(): void {
        if (!function_exists('woocommerce_store_api_register_endpoint_data')) return;
        woocommerce_store_api_register_endpoint_data([
            'endpoint' => CartSchema::IDENTIFIER, 'namespace' => 'hb-ucs',
            'data_callback' => function () {
                $packs = $this->packages();
                return $this->active ? ['packages' => wp_json_encode($packs)] : [];
            },
            'schema_callback' => static fn() => ['packages' => ['type' => 'string', 'readonly' => true]],
            'schema_type' => ARRAY_A,
        ]);
        if ($this->active) {
            woocommerce_store_api_register_endpoint_data([
                'endpoint' => CheckoutSchema::IDENTIFIER, 'namespace' => 'hb-ucs',
                'schema_callback' => static fn() => ['proof' => ['type' => 'string', 'required' => false]],
                'schema_type' => ARRAY_A,
            ]);
        }
    }

    private function decode($raw): array {
        if (!is_string($raw) || strlen($raw) > 32768) return [];
        $data = json_decode($raw, true, 6);
        return is_array($data) ? $data : [];
    }

    // Woo already checked the nonce. Never treat a posted automatic default as an explicit click.
    public function observe($data): void {
        if (!is_string($data) || !WC()->session) return;
        if (!preg_match('/(?:^|&)hb_ucs_shipping=([^&]*)/', $data, $match)) return;
        $proof = $this->decode(urldecode($match[1]));
        $confirmed = [];
        foreach ((array) WC()->session->get('hb_ucs_guard_offers', []) as $index => $offer) {
            $p = $proof[$index] ?? null;
            if (!is_array($p) || !is_string($p['id'] ?? null) || ($p['explicit'] ?? false) !== true) continue;
            $rate = $offer['rates'][$p['id']] ?? null;
            if (!$rate || ($p['token'] ?? '') !== $rate['token'] || ($rate['check'] && ($p['pickup'] ?? false) !== true)) continue;
            $confirmed[$index] = $rate + ['scope' => $offer['scope'], 'time' => time()];
            History::record($this->s, 'Keuze ontvangen', $index, $rate);
        }
        WC()->session->set('hb_ucs_guard_confirmed', $confirmed);
    }

    public function classic($data, $errors): void {
        $this->classicValidated = false;
        if (is_admin() && !wp_doing_ajax()) return;
        if (wp_doing_cron() || is_wc_endpoint_url('order-pay') || !WC()->cart || !WC()->cart->needs_shipping()) return;
        $proof = $this->decode(wp_unslash($_POST['hb_ucs_shipping'] ?? ''));
        if (!$this->validate($proof, (array) ($data['shipping_method'] ?? []))) {
            $errors->add('hb_ucs_shipping', $this->s['invalid']);
            return;
        }
        $this->classicValidated = true;
    }

    public function save($order): void {
        if (!$this->classicValidated) return;
        $this->classicValidated = false;
        if (!$this->matchesOrder($order)) throw new \Exception($this->s['invalid']);
        if ($this->s['history']) History::save($order);
    }

    public function block($order, $request): void {
        // PATCH/PUT update drafts. CheckoutOrder pays for an existing order.
        if ($request->get_method() !== 'POST' || !preg_match('~/checkout/?$~', $request->get_route())
            || !WC()->cart || !WC()->cart->needs_shipping()) return;
        $proof = $this->decode($request['extensions']['hb-ucs']['proof'] ?? '');
        if (!$this->validate($proof, null) || !$this->matchesOrder($order)) {
            throw new RouteException('hb_ucs_shipping', $this->s['invalid'], 409);
        }
        if ($this->s['history']) History::save($order);
    }

    // A late extension can still replace lines between checkout validation and order creation.
    private function matchesOrder($order): bool {
        if (!$this->active || !$this->s['enforce']) return true;
        $actual = [];
        foreach ($order->get_shipping_methods() as $line) {
            $actual[] = [$line->get_method_id(), (int) $line->get_instance_id(),
                wc_format_decimal((float) $line->get_total() + (float) $line->get_total_tax(), wc_get_price_decimals())];
        }
        sort($actual);
        sort($this->expectedLines);
        if ($actual === $this->expectedLines) return true;
        History::record($this->s, 'Verzendregels gewijzigd bij opslaan', '-', []);
        return false;
    }

    private function validate(array $proof, ?array $posted): bool {
        $packs = Policy::snapshot($this->s);
        $valid = !empty($packs);
        $this->expectedLines = [];
        $packages = WC()->shipping()->get_packages();
        $confirmed = [];
        if (!$valid) History::record($this->s, 'Geen verzendpakket', '-', []);
        foreach ($packs as $pack) {
            $i = $pack['index'];
            $id = $pack['selected'];
            $rate = $pack['rates'][$id] ?? [];
            if (isset($packages[$i]['rates'][$id])) {
                $method = $packages[$i]['rates'][$id];
                $this->expectedLines[] = [$method->get_method_id(), (int) $method->get_instance_id(), $rate['cost']];
            }
            $error = Policy::assess($this->s, $pack, $posted === null ? $id : ($posted[$i] ?? null), $proof[$i] ?? null);
            if ($error) {
                $valid = false;
            } elseif (!empty($proof[$i]['explicit'])) {
                $confirmed[$i] = $rate + ['scope' => $pack['scope'], 'time' => time()];
            }
            $event = $error ?: (isset($confirmed[$i]) ? 'Bevestigd' : 'Gecontroleerd');
            if (!$this->active) $event = 'Monitor · ' . ($rate['check'] ?? false ? 'Afhaalakkoord vereist' : 'Eindkeuze');
            History::record($this->s, $event, $i, $rate);
        }
        if ($this->active) WC()->session->set('hb_ucs_guard_confirmed', $confirmed);
        return $valid || !$this->active || !$this->s['enforce'];
    }
}
