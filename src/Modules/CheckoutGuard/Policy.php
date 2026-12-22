<?php
namespace HB\UCS\Modules\CheckoutGuard;

defined('ABSPATH') || exit;

/** No rate creation and no writes to WooCommerce's chosen_shipping_methods. */
final class Policy {
    public static function amount($rate): string {
        return wc_format_decimal((float) $rate->get_cost() + array_sum((array) $rate->get_taxes()), wc_get_price_decimals());
    }

    public static function prefer(array $s, $default, $rates, $previous) {
        if (!$previous || !is_array($rates)) return $default;
        if ($s['keep'] && isset($rates[$previous])) return $previous;
        $target = $s['pairs'][$previous] ?? '';
        if ($s['pairs_enabled'] && !isset($rates[$previous]) && isset($rates[$target])
            && Settings::compatible($s, $previous, $target)
            && !Settings::pickup($s, $target, $rates[$target]->get_method_id())
            && (float) self::amount($rates[$target]) === 0.0) return $target;
        return $default;
    }

    public static function snapshot(array $s): array {
        $wc = WC();
        if (!$wc->cart || !$wc->session || !$wc->cart->needs_shipping()) return [];
        $chosen = (array) $wc->session->get('chosen_shipping_methods', []);
        $result = [];
        foreach ($wc->shipping()->get_packages() as $index => $package) {
            $destination = $package['destination'] ?? [];
            $address = [];
            foreach (['country', 'state', 'postcode', 'city', 'address_1', 'address_2'] as $field) {
                $value = strtolower(trim($destination[$field] ?? ''));
                $address[] = $field === 'postcode' ? str_replace(' ', '', $value) : $value;
            }
            $items = [];
            foreach ($package['contents'] ?? [] as $key => $line) $items[$key] = $line['quantity'];
            ksort($items);
            $zone = wp_hash(wp_json_encode([$wc->session->get_customer_id(), get_woocommerce_currency(), $index, $address]));
            $scope = wp_hash(wp_json_encode([$zone, $items, $wc->cart->get_applied_coupons()]));
            $rates = [];
            foreach ($package['rates'] ?? [] as $key => $rate) {
                $pickup = Settings::pickup($s, $key, $rate->get_method_id());
                $cost = self::amount($rate);
                $check = $pickup && $s['pickup'] && ($s['sole'] || count($package['rates']) > 1);
                $rates[$key] = [
                    'id' => (string) $key, 'cost' => $cost, 'label' => wp_strip_all_tags($rate->get_label()),
                    'pickup' => $pickup, 'check' => $check,
                    'token' => wp_hash(wp_json_encode([$scope, $key, $rate->get_method_id(), $rate->get_instance_id(),
                        $check, $s['price'] ? $cost : null])),
                ];
            }
            $result[] = ['index' => (string) $index, 'selected' => (string) ($chosen[$index] ?? ''),
                'rates' => $rates, 'scope' => $scope, 'zone' => $zone];
        }
        return $result;
    }

    /** Compare submitted, selected and currently listed rate separately, including single-rate inputs. */
    public static function assess(array $s, array $pack, $posted, $proof): string {
        $id = $pack['selected'];
        $rate = $pack['rates'][$id] ?? null;
        if (!$rate || $id !== $posted) return 'Tarief ontbreekt of wijkt af';
        $required = $s['explicit'] || $s['changes'] || $s['price'] || $rate['check'];
        if (!$required) return '';
        if (!is_array($proof) || ($proof['id'] ?? '') !== $id || !is_string($proof['token'] ?? null)
            || !hash_equals($rate['token'], $proof['token'])) return 'Bevestiging ontbreekt of is verouderd';
        if ($rate['check'] && ($proof['pickup'] ?? false) !== true) return 'Afhaalakkoord ontbreekt';
        if ($s['explicit'] && ($proof['explicit'] ?? false) !== true) return 'Bewuste keuze ontbreekt';
        return '';
    }
}
