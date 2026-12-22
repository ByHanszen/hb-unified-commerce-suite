(() => {
    'use strict';
    if (!window.hbUcsShipping || window.hbUcsShipping.started) return;
    const cfg = JSON.parse(window.hbUcsShipping.config);
    window.hbUcsShipping.started = true;
    const state = new Map();
    const money = new Intl.NumberFormat(document.documentElement.lang || 'nl-NL', {
        style: 'currency', currency: cfg.priceFormat
    });
    function node(tag, text) {
        const element = document.createElement(tag);
        element.textContent = text;
        return element;
    }
    function parse(raw) {
        try {
            const values = JSON.parse(raw);
            return Array.isArray(values) ? values : [];
        } catch { return []; }
    }

    // Only an actual input or confirmation may turn an automatic default into a customer choice.
    function reconcile(pack, clicked) {
        const id = pack.selected;
        const rate = pack.rates[id];
        const last = state.get(pack.index);
        if (!rate) {
            state.delete(pack.index);
            return null;
        }
        if (last?.rate.token === rate.token && !clicked) {
            last.rate = rate;
            return last;
        }
        const mapped = cfg.pairs_enabled && last?.explicit && !last.rate.pickup && !rate.pickup &&
            cfg.pairs[last.rate.id] === id && Number(last.rate.cost) > 0 && Number(rate.cost) === 0 &&
            last.zone === pack.zone;
        const changed = !!last && !clicked && !mapped &&
            ((cfg.changes && (last.rate.id !== id || last.scope !== pack.scope)) ||
            (cfg.price && last.rate.cost !== rate.cost));
        const entry = {
            rate, scope: pack.scope, zone: pack.zone, changed,
            explicit: !!(clicked || mapped), pickup: false
        };
        state.set(pack.index, entry);
        return entry;
    }
    function receipt() {
        const proof = {};
        for (const [index, item] of state) {
            if (item.changed || (cfg.explicit && !item.explicit) || (item.rate.check && !item.pickup)) continue;
            proof[index] = { id: item.rate.id, token: item.rate.token, explicit: item.explicit, pickup: item.pickup };
        }
        return JSON.stringify(proof);
    }
    function render(panel, packs, publish, clickIndex) {
        const present = new Set(packs.map(p => p.index));
        for (const index of state.keys()) if (!present.has(index)) state.delete(index);
        panel.replaceChildren();
        for (const pack of packs) {
            const item = reconcile(pack, pack.index === clickIndex);
            if (!item) continue;
            const rate = item.rate;
            const box = document.createElement('section');
            const title = (packs.length > 1 ? 'Pakket ' + (packs.indexOf(pack) + 1) + ' · ' : '') +
                rate.label + ' · ' + money.format(Number(rate.cost));
            box.append(node('strong', title));
            if (item.changed && cfg.warning) box.append(node('p', cfg.changed));
            if (rate.check) {
                box.append(node('p', Object.keys(pack.rates).length === 1 ? cfg.only : cfg.pickup_message));
                if (cfg.address && cfg.location) box.append(node('p', cfg.location));
                const label = document.createElement('label');
                const input = document.createElement('input');
                input.type = 'checkbox';
                input.checked = item.pickup;
                input.autocomplete = 'off';
                input.addEventListener('change', event => {
                    if (!event.isTrusted) return;
                    item.explicit = item.pickup = input.checked;
                    item.changed = false;
                    publish(receipt());
                });
                label.append(input, node('span', cfg.accept));
                box.append(label);
            } else if (item.changed || (cfg.explicit && !item.explicit)) {
                const button = node('button', cfg.confirm);
                button.type = 'button';
                button.className = 'button';
                button.addEventListener('click', event => {
                    if (!event.isTrusted) return;
                    item.explicit = true;
                    item.changed = false;
                    button.replaceWith(node('span', ' · Bevestigd'));
                    publish(receipt());
                });
                box.append(document.createElement('br'), button);
            } else if (item.explicit) {
                box.append(node('span', ' · Bevestigd'));
            } else continue;
            panel.append(box);
        }
        publish(receipt());
    }
    function problem(panel, retry) {
        if (!cfg.health) return;
        const button = node('button', cfg.retry);
        button.type = 'button';
        button.className = 'button';
        button.onclick = () => { button.disabled = true; retry(); };
        panel.replaceChildren(node('p', cfg.loading), button);
    }
    function classic($) {
        const form = document.querySelector('form.checkout');
        if (!form) return;
        const field = document.createElement('input');
        field.name = 'hb_ucs_shipping';
        field.type = 'hidden';
        form.append(field);
        const panel = () => form.querySelector('[data-hb-rates]');
        const controls = 'input[name^="shipping_method["], select[name^="shipping_method["]';
        let pending = false;
        let retried = false;
        let timer;
        const publish = proof => { field.value = pending ? '' : proof; };
        function retry() {
            retried = true;
            $(document.body).trigger('update_checkout');
        }
        function watch() {
            clearTimeout(timer);
            if (!cfg.health) return;
            timer = setTimeout(() => {
                if (!retried && !pending) return retry();
                let target = panel();
                if (!target) {
                    target = document.createElement('div');
                    target.className = 'hb-ucs-panel hb-ucs-recovery';
                    form.append(target);
                }
                field.value = '';
                problem(target, retry);
            }, 12000);
        }
        function sync(index) {
            const target = panel();
            const packs = parse(target?.dataset.hbRates);
            if (!target || !packs.length) {
                field.value = '';
                if (pending || form.querySelector(controls) || form.querySelector('.woocommerce-shipping-totals')) watch();
                return;
            }
            const inputs = Array.from(form.querySelectorAll(controls)).filter(el =>
                !el.disabled && (el.checked || el.type === 'hidden' || el.tagName === 'SELECT'));
            for (const pack of packs) {
                const active = inputs.find(el => el.name === 'shipping_method[' + pack.index + ']');
                if (!active || !pack.rates[active.value]) {
                    field.value = '';
                    if (inputs.length) watch();
                    return;
                }
                pack.selected = active.value;
            }
            clearTimeout(timer);
            form.querySelector('.hb-ucs-recovery')?.remove();
            render(target, packs, publish, index);
        }
        // Capture before the WooCommerce AJAX request replaces the review table.
        form.addEventListener('change', event => {
            if (!event.isTrusted || !event.target.matches(controls)) return;
            sync(event.target.name.slice(16, -1));
        }, true);
        form.addEventListener('click', event => {
            if (!event.isTrusted || !event.target.matches('input[type="radio"][name^="shipping_method["]:checked')) return;
            sync(event.target.name.slice(16, -1));
        }, true);
        $(document.body).on('update_checkout.hbGuard', () => {
            // Include the last signed choice in Woo's own update request for the order history.
            pending = true;
            watch();
        }).on('updated_checkout.hbGuard', () => {
            pending = false;
            clearTimeout(timer);
            sync();
        });
        $(form).on('checkout_place_order.hbGuard', () => {
            if (!cfg.enforce) return;
            if (pending && cfg.health) {
                const target = panel();
                if (target) problem(target, retry);
                return false;
            }
            sync();
            const missing = panel()?.querySelector('button, input:not(:checked)');
            if (missing) {
                missing.focus();
                return false;
            }
        });
        sync();
    }
    function blocks() {
        const { createElement, useRef, useEffect } = window.wp.element;
        const { useSelect, dispatch } = window.wp.data;
        const { checkoutStore, cartStore } = window.wc.wcBlocksData;
        const Slot = window.wc.blocksCheckout.ExperimentalOrderMeta;
        function Control() {
            const panel = useRef(null);
            const raw = useSelect(select => select(cartStore).getCartData()?.extensions?.['hb-ucs']?.packages, []);
            const busy = useSelect(select => select(cartStore).isCustomerDataUpdating() ||
                select(cartStore).isAddressFieldsForShippingRatesUpdating() || select(cartStore).isShippingRateBeingSelected?.(), []);
            useEffect(() => {
                const publish = proof => dispatch(checkoutStore).setExtensionData('hb-ucs', { proof });
                const packs = parse(raw);
                const retry = () => dispatch(cartStore).invalidateResolutionForStoreSelector('getCartData');
                if (busy || !packs.length || packs.some(p => !p.rates[p.selected])) {
                    publish('');
                    panel.current.replaceChildren();
                    if (!cfg.health) return;
                    const timer = setTimeout(() => problem(panel.current, retry), 12000);
                    return () => clearTimeout(timer);
                }
                render(panel.current, packs, publish);
            }, [raw, busy]);
            return createElement('div', { className: 'hb-ucs-panel', ref: panel, 'aria-live': 'polite' });
        }
        window.wp.plugins.registerPlugin('hb-ucs-shipping', {
            scope: 'woocommerce-checkout',
            render: () => createElement(Slot, null, createElement(Control))
        });
    }
    if (cfg.block) blocks();
    else window.jQuery(() => classic(window.jQuery));
})();
