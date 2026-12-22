<?php
namespace HB\UCS\Modules\CheckoutGuard;

defined('ABSPATH') || exit;

final class History {
    private const SESSION = 'hb_ucs_shipping_events';

    public static function recent(array $s): array {
        if (!$s['debug']) return [];
        $cutoff = time() - $s['days'] * DAY_IN_SECONDS;
        return array_values(array_filter((array) get_transient(self::SESSION),
            static fn($e) => is_array($e) && $e['time'] >= $cutoff));
    }

    public static function record(array $s, string $event, $index, array $rate): void {
        if (!$s['history'] && !$s['debug']) return;
        $session = WC()->session;
        if (!$session) return;
        $entry = ['mode' => $s['mode'], 'event' => $event, 'package' => (string) $index,
            'id' => sanitize_text_field($rate['id'] ?? ''), 'cost' => $rate['cost'] ?? '',
            'currency' => get_woocommerce_currency()];
        $events = (array) $session->get(self::SESSION, []);
        foreach (array_reverse($events) as $last) {
            if ($last['package'] !== (string) $index) continue;
            unset($last['time']);
            if ($last === $entry) return;
            break;
        }
        $entry['time'] = time();
        $events[] = $entry;
        $session->set(self::SESSION, array_slice($events, -32));
        if ($s['debug']) {
            $recent = self::recent($s);
            array_unshift($recent, $entry);
            set_transient(self::SESSION, array_slice($recent, 0, 100), $s['days'] * DAY_IN_SECONDS);
        }
    }

    public static function save($order): void {
        $order->update_meta_data('_hb_ucs_shipping_history', WC()->session->get(self::SESSION, []));
    }

    public static function clear(): void {
        if (WC()->session) {
            WC()->session->__unset(self::SESSION);
            WC()->session->__unset('hb_ucs_guard_confirmed');
            WC()->session->__unset('hb_ucs_guard_offers');
        }
    }
}
