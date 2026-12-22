<?php
namespace HB\UCS\Modules\CheckoutGuard;

defined('ABSPATH') || exit;

final class Settings {
    public const KEY = 'hb_ucs_shipping_guard';
    public const FLAGS = [
        'classic' => 'Klassieke checkout (ook Elementor)',
        'blocks' => 'WooCommerce Checkout Block en Store API',
        'explicit' => 'Vraag om een bewuste keuze voor ieder pakket',
        'keep' => 'Behoud het gekozen tarief als het nog beschikbaar is',
        'changes' => 'Vraag opnieuw bevestiging bij een automatische wissel',
        'price' => 'Vraag opnieuw bevestiging bij prijswijzigingen',
        'pickup' => 'Vraag afzonderlijk akkoord voor winkelafhaal',
        'sole' => 'Vraag ook akkoord als afhalen de enige mogelijkheid is',
        'address' => 'Toon het winkeladres bij afhalen',
        'warning' => 'Toon een waarschuwing als de keuze vervalt',
        'pairs_enabled' => 'Sta de ingestelde overgangen naar gratis bezorging toe',
        'enforce' => 'Blokkeer een ontbrekende of ongeldige bevestiging vóór betaling',
        'health' => 'Controleer het laden van tarieven en bied herstel aan',
        'cache' => 'Bescherm dynamische pagina’s en WooCommerce-verzoeken tegen paginacache',
        'scripts' => 'Bescherm de volgorde van checkout-scripts bij optimalisatie',
        'rocket' => 'Sluit checkout-scripts en hun afhankelijkheden uit van Cloudflare Rocket Loader',
        'no_optimize' => 'Schakel LiteSpeed-paginaoptimalisatie volledig uit op winkelwagen en checkout',
        'history' => 'Bewaar het verzendverloop bij de bestelling',
        'debug' => 'Bewaar tijdelijk technische gebeurtenissen',
        'delete' => 'Verwijder instellingen bij deïnstallatie (orderhistorie blijft bewaard)',
    ];
    public const TEXTS = [
        'accept' => 'Ik bevestig dat ik mijn bestelling zelf kom afhalen.',
        'only' => 'Verzending naar dit adres is niet mogelijk. Je kunt deze bestelling uitsluitend afhalen.',
        'pickup_message' => 'Je bestelling wordt niet verzonden. Je hebt gekozen voor afhalen.',
        'changed' => 'De verzendkeuze of de kosten zijn gewijzigd. Controleer en bevestig je keuze opnieuw.',
        'confirm' => 'Verzendkeuze bevestigen',
        'invalid' => 'Controleer en bevestig de verzendkeuze voor elk pakket voordat je verdergaat.',
        'loading' => 'De verzendmogelijkheden zijn nog niet geladen. Controleer je adres en probeer opnieuw.',
        'retry' => 'Verzendmogelijkheden opnieuw laden',
        'location' => '',
    ];

    public static function defaults(): array {
        return array_merge(array_fill_keys(array_keys(self::FLAGS), true), self::TEXTS, [
            'mode' => 'monitor', 'no_optimize' => false, 'debug' => false, 'delete' => false, 'pairs_enabled' => false,
            'pickup_ids' => ['local_pickup', 'pickup_location'], 'pairs' => [], 'days' => 7,
        ]);
    }

    public static function read(): array {
        return array_replace(self::defaults(), (array) get_option(self::KEY, []));
    }

    public static function sanitize(array $raw): array {
        $s = self::defaults();
        foreach (self::FLAGS as $key => $_) {
            $s[$key] = !empty($raw[$key]);
        }
        foreach (self::TEXTS as $key => $default) {
            $s[$key] = sanitize_text_field($raw[$key] ?? '') ?: $default;
        }
        $s['mode'] = ($raw['mode'] ?? '') === 'active' ? 'active' : 'monitor';
        $s['days'] = max(1, min(30, (int) ($raw['days'] ?? 7)));
        $s['pickup_ids'] = [];
        foreach ((array) ($raw['pickup_ids'] ?? []) as $id) {
            if (self::id($id) && self::kind($id) !== 'service') $s['pickup_ids'][] = $id;
        }
        if ($s['pickup'] && !$s['pickup_ids']) {
            throw new \InvalidArgumentException('Kies minstens één afhaalmethode of zet de afhaalcontrole uit.');
        }
        foreach ((array) ($raw['from'] ?? []) as $i => $from) {
            $to = $raw['to'][$i] ?? '';
            if (!$from && !$to) continue;
            if (!self::id($from) || !self::id($to) || $from === $to || isset($s['pairs'][$from])
                || !self::compatible($s, $from, $to)) {
                throw new \InvalidArgumentException('Controleer de tariefkoppelingen. Gebruik één doel per bron en koppel nooit winkelafhaal of verschillende bezorgvormen.');
            }
            $s['pairs'][$from] = $to;
        }
        return $s;
    }

    private static function id($value): bool {
        return is_string($value) && (bool) preg_match('/^[a-zA-Z0-9_.:-]{1,160}$/D', $value);
    }

    public static function kind(string $id): string {
        $type = explode(':', $id)[0];
        if ($type === 'qlssp') return 'service';
        return in_array($type, ['local_pickup', 'pickup_location'], true) ? 'pickup' : 'delivery';
    }

    public static function pickup(array $s, string $key, string $type): bool {
        return self::kind($key) !== 'service' && $type !== 'qlssp'
            && (in_array($key, $s['pickup_ids'], true) || in_array($type, $s['pickup_ids'], true));
    }

    public static function compatible(array $s, string $from, string $to): bool {
        return self::kind($from) !== 'pickup' && self::kind($from) === self::kind($to)
            && !self::pickup($s, $from, explode(':', $from)[0])
            && !self::pickup($s, $to, explode(':', $to)[0]);
    }
}
