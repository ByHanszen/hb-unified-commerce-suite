<?php
namespace HB\UCS\Modules\CheckoutGuard;

use HB\UCS\Modules\B2B\Support\Validator;

defined('ABSPATH') || exit;

final class Admin {
    private const PAGE = 'hb-ucs-shipping';

    public function init(): void {
        add_action('admin_menu', function () {
            add_submenu_page('hb-ucs', 'Checkout & verzendcontrole', 'Checkout & verzendcontrole',
                'manage_options', self::PAGE, [$this, 'render']);
        }, 20);
        add_action('admin_post_hb_ucs_shipping_save', [$this, 'save']);
        add_action('woocommerce_admin_order_data_after_order_details', [$this, 'order']);
    }

    private function enabled(): bool {
        return !empty(get_option('hb_ucs_settings', [])['modules']['checkout_guard']);
    }

    public function save(): void {
        if (!current_user_can('manage_options')) wp_die('Geen toegang.', '', ['response' => 403]);
        check_admin_referer('hb_ucs_shipping_save');
        try {
            $s = Settings::sanitize((array) wp_unslash($_POST['guard'] ?? []));
        } catch (\InvalidArgumentException $e) {
            wp_die(esc_html($e->getMessage()), '', ['back_link' => true]);
        }
        $old = Settings::read();
        update_option(Settings::KEY, $s, false);
        if (!$s['debug'] || $s['days'] !== $old['days']) delete_transient('hb_ucs_shipping_events');
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE . '&saved=1'));
        exit;
    }

    public function order($order): void {
        if (!$this->enabled() || !Settings::read()['history'] || !is_a($order, 'WC_Order')) return;
        $events = $order->get_meta('_hb_ucs_shipping_history');
        if (!$events || !is_array($events)) return;
        echo '<div class="order_data_column" style="clear:both;width:100%"><h3>Verzendcontrole</h3>';
        $this->events($events);
        echo '</div>';
    }

    private function events(array $events): void {
        echo '<table class="widefat striped"><thead><tr><th>Tijd</th><th>Modus</th><th>Gebeurtenis</th><th>Pakket</th><th>Tarief</th><th>Incl. btw</th></tr></thead><tbody>';
        foreach ($events as $row) {
            echo '<tr>';
            foreach ([wp_date('d-m H:i:s', $row['time']), $row['mode'], $row['event'], $row['package'],
                $row['id'], $row['cost'] . ' ' . $row['currency']] as $value) {
                echo '<td>' . esc_html((string) $value) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    private function options(array $rates, array $selected): void {
        foreach ($rates as $key => $label) {
            printf('<option value="%s" %s>%s</option>', esc_attr($key),
                selected(in_array((string) $key, $selected, true), true, false), esc_html($label));
        }
    }

    public function render(): void {
        if (!current_user_can('manage_options')) return;
        $s = Settings::read();
        $url = admin_url('admin.php?page=' . self::PAGE);
        $diag = isset($_GET['diagnose']);
        echo '<div class="wrap"><h1>Checkout &amp; verzendcontrole</h1>';
        echo '<p>Module <strong>' . ($this->enabled() ? ($s['mode'] === 'monitor' ? 'alleen monitoren' : 'actief') : 'uitgeschakeld') . '</strong> · <a href="' . esc_url(admin_url('admin.php?page=hb-ucs')) . '">Hoofdschakelaar</a></p>';
        echo '<nav class="nav-tab-wrapper"><a class="nav-tab ' . (!$diag ? 'nav-tab-active' : '') . '" href="' . esc_url($url) . '">Instellingen</a><a class="nav-tab ' . ($diag ? 'nav-tab-active' : '') . '" href="' . esc_url($url . '&diagnose=1') . '">Diagnose</a></nav>';
        if (!class_exists('WooCommerce')) {
            echo '<p>WooCommerce is vereist.</p></div>';
            return;
        }
        if ($diag) {
            $this->diagnose($s);
            echo '</div>';
            return;
        }
        if (isset($_GET['saved'])) echo '<div class="notice notice-success"><p>Instellingen opgeslagen.</p></div>';
        $rates = Validator::shipping_choices() + ['local_pickup' => 'Alle winkelafhaalmethoden', 'pickup_location' => 'Afhaallocaties in Checkout Blocks'];
        foreach (array_merge($s['pickup_ids'], array_keys($s['pairs']), array_values($s['pairs'])) as $id) {
            $rates[$id] ??= $id . ' (eerder opgeslagen)';
        }
        ?>
        <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
            <input type="hidden" name="action" value="hb_ucs_shipping_save">
            <?php wp_nonce_field('hb_ucs_shipping_save'); ?>
            <h2>Werking</h2>
            <select name="guard[mode]" aria-label="Modus">
                <option value="monitor" <?php selected($s['mode'], 'monitor'); ?>>Alleen monitoren</option>
                <option value="active" <?php selected($s['mode'], 'active'); ?>>Actief</option>
            </select>
            <p>Monitoren registreert de oorspronkelijke keuzes zonder de klant te onderbreken. In de actieve modus is de blokkering de laatste controle. Schakel deze alleen uit voor onderzoek.</p>
            <?php foreach (Settings::FLAGS as $key => $label):
                $sections = ['pickup' => 'Afhalen en tariefwissels', 'health' => 'Laden en caching', 'history' => 'Registratie'];
                if (isset($sections[$key])) echo '<h2>' . esc_html($sections[$key]) . '</h2>'; ?>
                <p><label><input type="checkbox" name="guard[<?php echo esc_attr($key); ?>]" value="1" <?php checked($s[$key]); ?>> <?php echo esc_html($label); ?></label></p>
            <?php endforeach; ?>
            <label>Technische log bewaren (dagen) <input name="guard[days]" type="number" min="1" max="30" value="<?php echo (int) $s['days']; ?>"></label>
            <h2>Welke tarieven zijn winkelafhaal?</h2>
            <p>Een methodetype geldt voor alle zones. Verwijder het type als je alleen losse instanties wilt selecteren. PostNL-servicepunten zijn uitgesloten.</p>
            <select multiple size="7" style="width:95%" name="guard[pickup_ids][]" aria-label="Afhaaltarieven">
                <?php $this->options(array_filter($rates, fn($id) => Settings::kind($id) !== 'service', ARRAY_FILTER_USE_KEY), $s['pickup_ids']); ?>
            </select>
            <h2>Overgang naar gratis verzending</h2>
            <p>Koppel alleen dezelfde bezorgvorm in dezelfde zone. Kies de exacte tarieven. Een lege rij wordt genegeerd. Wis beide keuzes om een regel te verwijderen.</p>
            <?php $pairs = $s['pairs'];
            for ($i = 0; $i < count($pairs) + 3; $i++):
                $from = array_keys($pairs)[$i] ?? ''; ?>
                <p><select style="width:45%" name="guard[from][]" aria-label="Betaald tarief"><option value="">Betaald tarief</option><?php $this->options($rates, [$from]); ?></select>
                → <select style="width:45%" name="guard[to][]" aria-label="Gratis tarief"><option value="">Gratis tarief</option><?php $this->options($rates, [$pairs[$from] ?? '']); ?></select></p>
            <?php endfor; ?>
            <h2>Teksten op de checkout</h2>
            <?php $labels = ['accept'=>'Akkoord afhalen','only'=>'Alleen afhalen','pickup_message'=>'Winkelafhaal','changed'=>'Wijziging','confirm'=>'Bevestigingsknop','invalid'=>'Validatiefout','loading'=>'Laadprobleem','retry'=>'Herstelknop','location'=>'Winkeladres (leeg gebruikt het WooCommerce-adres)'];
            foreach ($labels as $key => $label): ?>
                <p><label><?php echo esc_html($label); ?><br><input type="text" name="guard[<?php echo esc_attr($key); ?>]" class="large-text" value="<?php echo esc_attr($s[$key]); ?>"></label></p>
            <?php endforeach; ?>
            <?php submit_button('Instellingen opslaan'); ?>
        </form></div>
        <?php
    }

    private function diagnose(array $s): void {
        echo '<h2>Technische controle</h2><ul>';
        $checks = [
            'WooCommerce' => WC_VERSION,
            'Checkout' => has_block('woocommerce/checkout', wc_get_page_id('checkout')) ? 'Checkout Block' : 'Klassiek of paginabouwer',
            'LiteSpeed Cache' => defined('LSCWP_V') ? LSCWP_V : 'Niet gedetecteerd',
            'Externe objectcache' => wp_using_ext_object_cache() ? 'Actief' : 'Niet actief',
            'Redis' => defined('WP_REDIS_VERSION') ? WP_REDIS_VERSION : 'Niet vastgesteld',
            'QLS-locatiekiezer' => function_exists('qls_servicepoint_checkout_company_id') ? 'Gedetecteerd' : 'Niet gedetecteerd',
            'Validatie' => $this->enabled() && $s['mode'] === 'active' && $s['enforce'] ? 'Ingeschakeld voor geselecteerde checkouts' : 'Geen blokkering',
            'LiteSpeed-scriptbescherming' => has_filter('litespeed_optm_js_defer_exc') && $s['scripts'] && $this->enabled() && $s['mode'] === 'active' ? 'Filter geregistreerd' : 'Niet actief',
        ];
        foreach ($checks as $key => $value) echo '<li><b>' . esc_html($key) . '</b> · ' . esc_html($value) . '</li>';
        echo '</ul><p>De controle leest de pagina’s in je huidige sessie. Controleer daarnaast als gast de CDN-regels voor de winkelwagen, checkout, wc-ajax en Store API. Een cache-miss is geen bewijs van een permanente uitzondering.</p>';
        echo '<button class="button" type="button" id="hb-check-shipping" data-cart="' . esc_url(wc_get_cart_url()) . '" data-checkout="' . esc_url(wc_get_checkout_url()) . '">Checkout controleren</button><pre id="hb-check-result" role="status"></pre>';
        wp_enqueue_script('hb-ucs-guard-diagnose', plugin_dir_url(__FILE__) . 'assets/diagnose.js', [], HB_UCS_VERSION, true);
        echo '<h2>Recente technische gebeurtenissen</h2>';
        $this->events(History::recent($s));
    }
}
