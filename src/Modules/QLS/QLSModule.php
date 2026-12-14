<?php
// =============================
// src/Modules/QLS/QLSModule.php
// =============================
namespace HB\UCS\Modules\QLS;

use HB\UCS\Core\Settings;

if (!defined('ABSPATH')) exit;

class QLSModule {
    // Metas behouden voor backward compatibility
    const META_PRODUCT = '_hb_qls_exclude_product'; // 1/0 (manual per product)
    const META_ORDER   = '_hb_qls_exclude_order';   // 1/0 (manual per order)
    const META_ORDER_LEGACY = '_qls_exclude';       // 1/0 (oude plugin/meta-compat)
    const SERVICEPOINT_PLUGIN_SLUG = 'qlsgroup-woocommerce-service-points';

    public function init(): void {
        if (!class_exists('WooCommerce')) {
            return;
        }

        // Product metabox
        add_action('add_meta_boxes', [$this, 'add_product_metabox']);
        add_action('save_post_product', [$this, 'save_product_meta'], 10, 3);

        // Order metabox
        add_action('add_meta_boxes', [$this, 'add_order_metabox']);
        add_action('save_post_shop_order', [$this, 'save_order_meta'], 10, 3);
        add_action('woocommerce_process_shop_order_meta', [$this, 'save_order_meta'], 60, 2);

        // Centrale filter voor connector (herbruikbaar in rest-filter en batch tools)
        add_filter('hb_ucs_qls_should_send_order', [$this, 'should_send_order'], 10, 2);

        // REST API: filter orders voor geselecteerde API user
        add_filter('rest_post_dispatch', [$this, 'rest_filter_orders_for_api_user'], 10, 3);
        add_filter('woocommerce_rest_orders_prepare_object_query', [$this, 'rest_filter_order_query'], 100, 2);

        if ($this->has_active_servicepoint_plugin()) {
            add_action('wp', [$this, 'setup_servicepoint_page']);
            add_action('woocommerce_checkout_update_order_review', [$this, 'setup_servicepoint_rates'], 10, 0);
        }
    }

    private function has_active_servicepoint_plugin(): bool {
        $active_plugins = (array) get_option('active_plugins', []);

        foreach ($active_plugins as $plugin_file) {
            if (is_string($plugin_file) && strpos($plugin_file, self::SERVICEPOINT_PLUGIN_SLUG) !== false) {
                return true;
            }
        }

        if (is_multisite()) {
            $network_plugins = (array) get_site_option('active_sitewide_plugins', []);

            foreach (array_keys($network_plugins) as $plugin_file) {
                if (is_string($plugin_file) && strpos($plugin_file, self::SERVICEPOINT_PLUGIN_SLUG) !== false) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * QLS 1.3 enqueues its DOMContentLoaded listener while rendering a rate.
     * An AJAX response can replace that rate but cannot print a new wp_footer.
     * Take over only that callback, leaving QLS validation and persistence intact.
     */
    public function setup_servicepoint_page(): void {
        if (is_cart()) {
            // The cart has no #order_review for the vendor's MutationObserver.
            remove_action('woocommerce_after_shipping_rate', 'qls_servicepoint_checkout_company_id');
            return;
        }
        if (!is_checkout() || is_wc_endpoint_url() || has_block('woocommerce/checkout')) {
            return;
        }
        if ($this->setup_servicepoint_rates()) {
            add_action('wp_enqueue_scripts', [$this, 'enqueue_servicepoint_assets']);
            add_filter('litespeed_optm_js_defer_exc', static function ($excludes) {
                $excludes[] = 'hb-ucs-qls.js';
                return $excludes;
            });
        }
    }

    /** Also runs in WooCommerce's separate update_order_review request. */
    public function setup_servicepoint_rates(): bool {
        if (!remove_action('woocommerce_after_shipping_rate', 'qls_servicepoint_checkout_company_id')) {
            return false;
        }
        add_action('woocommerce_after_shipping_rate', [$this, 'render_servicepoint_rate'], 10, 2);
        return true;
    }

    public function enqueue_servicepoint_assets(): void {
        $base = plugin_dir_url(__FILE__) . 'assets/';
        wp_enqueue_style('hb-ucs-qls', $base . 'hb-ucs-qls.css', [], HB_UCS_VERSION);
        wp_enqueue_script('hb-ucs-qls', $base . 'hb-ucs-qls.js', ['jquery'], HB_UCS_VERSION, false);
    }

    public function render_servicepoint_rate($rate, $index): void {
        if ('qlssp' !== $rate->get_method_id()) {
            return;
        }
        // Keep the company ID in the fragment, never in a stale window global.
        $method = \WC_Shipping_Zones::get_shipping_method($rate->get_instance_id());
        $company = $method ? trim((string) $method->get_option('qls_company_id')) : '';
        ?>
        <span class="hb-qls-rate" data-company="<?php echo esc_attr($company); ?>"
              data-package="<?php echo esc_attr((string) $index); ?>" data-rate="<?php echo esc_attr($rate->get_id()); ?>">
            <button type="button" class="button alt hb-qls-select" hidden><?php esc_html_e('Selecteer servicepunt', 'hb-ucs'); ?></button>
            <span class="hb-qls-status" role="status"><?php esc_html_e('De locatiekiezer wordt geladen. Vernieuw de pagina als dit bericht blijft staan.', 'hb-ucs'); ?></span>
        </span>
        <?php
    }

    /* -----------------------------
     * Product metabox
     * ----------------------------- */
    public function add_product_metabox(): void {
        add_meta_box(
            'hb_qls_product_exclude',
            __('QLS: Order meenemen?', 'hb-ucs'),
            [$this, 'render_product_metabox'],
            'product',
            'side',
            'default'
        );
    }

    public function render_product_metabox(\WP_Post $post): void {
        $val = get_post_meta($post->ID, self::META_PRODUCT, true) === '1' ? '1' : '0';
        wp_nonce_field('hb_qls_product_meta', 'hb_qls_product_meta_nonce');
        echo '<p>';
        echo '<label>';
        echo '<input type="checkbox" name="hb_qls_exclude_product" value="1" ' . checked($val, '1', false) . ' /> ';
        esc_html_e('Product uitsluiten van QLS.', 'hb-ucs');
        echo '</label>';
        echo '</p>';
        echo '<p class="description">' . esc_html__('Orders met dit product worden niet doorgezet naar QLS.', 'hb-ucs') . '</p>';
    }

    public function save_product_meta(int $post_id, $post, bool $update): void {
        // Autosave/bulk/quick skip
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (wp_is_post_revision($post_id)) return;
        if (defined('DOING_AJAX') && DOING_AJAX) {
            // alleen bewaren bij expliciete save in editor, laat ajax (quick edit) met rust
            return;
        }
        if (!isset($_POST['hb_qls_product_meta_nonce']) || !wp_verify_nonce($_POST['hb_qls_product_meta_nonce'], 'hb_qls_product_meta')) return;
        if (!current_user_can('edit_post', $post_id)) return;

        $val = isset($_POST['hb_qls_exclude_product']) ? '1' : '0';
        update_post_meta($post_id, self::META_PRODUCT, $val);
    }

    /* -----------------------------
     * Order metabox
     * ----------------------------- */
    public function add_order_metabox(): void {
        add_meta_box(
            'hb_qls_order_exclude',
            __('QLS: Order meenemen?', 'hb-ucs'),
            [$this, 'render_order_metabox'],
            array_values(array_unique(['shop_order', function_exists('wc_get_page_screen_id') ? wc_get_page_screen_id('shop-order') : 'woocommerce_page_wc-orders'])),
            'side',
            'default'
        );
    }

    public function render_order_metabox($post): void {
        $order = $post instanceof \WC_Order ? $post : wc_get_order($post instanceof \WP_Post ? $post->ID : $post);
        if (!$order) return;
        $val = $this->get_order_exclusion_meta($order, self::META_ORDER) === '1' ? '1' : '0';
        wp_nonce_field('hb_qls_order_meta', 'hb_qls_order_meta_nonce');
        echo '<p>';
        echo '<label>';
        echo '<input type="checkbox" name="hb_qls_exclude_order" value="1" ' . checked($val, '1', false) . ' /> ';
        esc_html_e('Deze order uitsluiten van QLS.', 'hb-ucs');
        echo '</label>';
        echo '</p>';

        // Toon ook legacy meta als debug-info
        $legacy = $this->get_order_exclusion_meta($order, self::META_ORDER_LEGACY);
        if ($legacy !== '') {
            echo '<p class="description">' . esc_html(sprintf(__('Legacy meta (%s): %s', 'hb-ucs'), self::META_ORDER_LEGACY, $legacy)) . '</p>';
        }
    }

    public function save_order_meta(int $post_id, $post = null, bool $update = true): void {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (wp_is_post_revision($post_id)) return;
        if (!isset($_POST['hb_qls_order_meta_nonce']) || !wp_verify_nonce($_POST['hb_qls_order_meta_nonce'], 'hb_qls_order_meta')) return;
        if (!current_user_can('edit_shop_order', $post_id)) return;

        $order = $post instanceof \WC_Order ? $post : wc_get_order($post_id);
        if (!$order || $order->get_type() !== 'shop_order') return;
        $val = isset($_POST['hb_qls_exclude_order']) ? '1' : '0';
        $order->update_meta_data(self::META_ORDER, $val);
        if (!$order->meta_exists(self::META_ORDER_LEGACY)) {
            $legacy = get_post_meta($post_id, self::META_ORDER_LEGACY, true);
            if ($legacy !== '') $order->update_meta_data(self::META_ORDER_LEGACY, $legacy);
        }
        // Saving the full order here can re-enter save_post_shop_order on the posts datastore.
        $order->save_meta_data();
    }

    private function get_order_exclusion_meta(\WC_Order $order, string $key): string {
        if ($order->meta_exists($key)) return (string) $order->get_meta($key, true);
        // Legacy values are read only when the active order store has no value.
        return (string) get_post_meta($order->get_id(), $key, true);
    }

    /* -----------------------------
     * Beslislogica
     * ----------------------------- */
    public function should_send_order(bool $allow, int $order_id): bool {
        if (!$allow) return false;
        $order = wc_get_order($order_id);
        if (!$order) return false;

        $opt = get_option(Settings::OPT_QLS, []);

        // 0) Legacy/handmatige overrides
        $legacy = $this->get_order_exclusion_meta($order, self::META_ORDER_LEGACY);
        if ($legacy === '1') return false; // oude plugin exclude
        // legacy '0' = expliciet toestaan -> ga door

        $manual = $this->get_order_exclusion_meta($order, self::META_ORDER);
        if ($manual === '1') return false; // handmatig uitgesloten
        // manual '0' = expliciet toelaten -> ga door

        // 1) Shipping instance_id uitsluitingen
        $excluded_instances = array_map('intval', (array)($opt['excluded_shipping_instance_ids'] ?? []));
        if (!empty($excluded_instances)) {
            foreach ($order->get_shipping_methods() as $ship_item) {
                $iid = (int) $ship_item->get_instance_id();
                if ($iid && in_array($iid, $excluded_instances, true)) {
                    return false;
                }
            }
        }

        // 2) Shipping method_id (type) uitsluitingen
        $excluded_method_ids = array_map('strval', (array)($opt['excluded_shipping_method_ids'] ?? []));
        if (!empty($excluded_method_ids)) {
            foreach ($order->get_shipping_methods() as $ship_item) {
                $mid = (string) $ship_item->get_method_id();
                if (in_array($mid, $excluded_method_ids, true)) {
                    return false;
                }
            }
        }

        // 3) Product niveau exclusions (handmatig per product)
        foreach ($order->get_items('line_item') as $item) {
            if (!is_object($item) || !method_exists($item, 'get_product_id')) {
                continue;
            }
            $pid = (int) $item->get_product_id();
            if ($pid && get_post_meta($pid, self::META_PRODUCT, true) === '1') {
                return false;
            }
        }

        return true;
    }

    /* -----------------------------
     * REST API filtering
     * ----------------------------- */
    public function rest_filter_order_query(array $args, \WP_REST_Request $request): array {
        if (!$this->is_qls_order_request($request) || !preg_match('~^/wc/v[23]/orders/?$~', $request->get_route()) || $request->get_method() !== 'GET') return $args;
        // Evaluate the same exclusion policy before pagination and total counting.
        // CRUD queries work with both HPOS and the legacy order store.
        $excluded = array_merge((array) ($args['post__not_in'] ?? []), (array) ($args['exclude'] ?? []));
        $page = 1;
        do {
            // v3 finishes its status/created_via filters after this hook. Build
            // exclusions independently so those later constraints remain valid.
            $query = ['type' => 'shop_order', 'status' => array_keys(get_post_stati()), 'limit' => 200, 'page' => $page, 'offset' => ($page - 1) * 200, 'return' => 'ids', 'paginate' => false];
            // Keep the controller's exact date predicates (including GMT/local
            // columns, modified dates and boundary inclusivity). Without this,
            // every small QLS import hydrates the entire order history.
            // Both CPT and HPOS accept this WP-style date_query.
            if (!empty($args['date_query'])) $query['date_query'] = $args['date_query'];
            if (!empty($args['post__in'])) $query['post__in'] = $args['post__in'];
            // Offset pagination must have a deterministic tie breaker.
            $query['orderby'] = 'ID';
            $query['order'] = 'ASC';
            $ids = (array) wc_get_orders($query);
            foreach ($ids as $id) {
                if (!apply_filters('hb_ucs_qls_should_send_order', true, (int) $id)) $excluded[] = (int) $id;
            }
            $page++;
        } while (count($ids) === 200);
        $args['post__not_in'] = array_values(array_unique(array_map('intval', $excluded)));
        // WP_Query ignores post__not_in when post__in is present. Keep the
        // explicit include list consistent as well (an empty list means all).
        if (!empty($args['post__in'])) {
            $args['post__in'] = array_values(array_diff(array_map('intval', (array) $args['post__in']), $args['post__not_in']));
            if (empty($args['post__in'])) $args['post__in'] = [0];
        }
        return $args;
    }

    private function is_qls_order_request(\WP_REST_Request $request): bool {
        if (!preg_match('~^/wc/v[23]/orders(?:/\d+)?/?$~', $request->get_route())) return false;
        $opt = get_option(Settings::OPT_QLS, []);
        $apiUserId = (int) ($opt['api_user_id'] ?? 0);
        return $apiUserId > 0 && get_current_user_id() === $apiUserId;
    }

    public function rest_filter_orders_for_api_user($response, \WP_REST_Server $server, \WP_REST_Request $request) {
        // Alleen voor wc/v3 orders endpoints
        $route = $request->get_route();
        if (!$this->is_qls_order_request($request)) {
            return $response;
        }

        $opt = get_option(Settings::OPT_QLS, []);
        $api_user_id = (int) ($opt['api_user_id'] ?? 0);
        if ($api_user_id <= 0) return $response;

        // Alleen toepassen voor de ingestelde gebruiker
        $current = get_current_user_id();
        if ((int) $current !== $api_user_id) return $response;

        if (!($response instanceof \WP_REST_Response)) return $response;

        $data = $response->get_data();
        if (is_array($data) && isset($data[0]) && is_array($data[0])) {
            // The collection and X-WP-Total headers already share the filtered query.
            return $response;
        }

        // Single (detail)
        if (is_object($data) && isset($data->id)) {
            $oid = (int) $data->id;
            if ($oid > 0 && !apply_filters('hb_ucs_qls_should_send_order', true, $oid)) {
                return new \WP_Error('hb_ucs_qls_excluded', __('Order is uitgesloten voor deze API gebruiker.', 'hb-ucs'), ['status'=>404]);
            }
            return $response;
        }

        if (is_array($data) && isset($data['id'])) {
            // Sommige responses komen als assoc array terug
            $oid = (int) $data['id'];
            if ($oid > 0 && !apply_filters('hb_ucs_qls_should_send_order', true, $oid)) {
                return new \WP_Error('hb_ucs_qls_excluded', __('Order is uitgesloten voor deze API gebruiker.', 'hb-ucs'), ['status'=>404]);
            }
            return $response;
        }

        return $response;
    }
}
