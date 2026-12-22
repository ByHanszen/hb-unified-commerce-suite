(function () {
    'use strict';

    if (document.documentElement.hasAttribute('data-hb-qls-loaded')) return;
    document.documentElement.setAttribute('data-hb-qls-loaded', '');

    const origin = 'https://embed.pakketdienstqls.nl';
    const rateSelector = 'form.checkout .hb-qls-rate';
    const methodSelector = 'form.checkout [name="shipping_method[0]"]';
    const isServicePoint = value => value === 'qlssp' || value.startsWith('qlssp:');
    let selected = null;
    let picker = null;

    // QLS 1.3 validates package zero and stores a single code per order.
    function current() {
        const method = Array.from(document.querySelectorAll(methodSelector)).find(el =>
            !el.disabled && (el.checked || el.type === 'hidden' || el.tagName === 'SELECT'));
        if (!method || !isServicePoint(method.value)) return null;
        const form = method.form;
        const row = Array.from(form.querySelectorAll('.hb-qls-rate')).find(el =>
            el.dataset.package === '0' && el.dataset.rate === method.value);
        if (!row) return null;

        const prefix = form.querySelector('#ship-to-different-address-checkbox:checked') ? 'shipping_' : 'billing_';
        const field = name => (form.elements.namedItem(prefix + name)?.value || '').trim().toUpperCase();
        const country = field('country');
        const postcode = field('postcode').replace(/\s/g, '');
        const company = row.dataset.company;
        const key = JSON.stringify([method.value, company, country, postcode]);
        return { row, form, country, postcode, company, key };
    }

    function closePicker() {
        if (!picker) return;
        const { dialog, timer } = picker;
        picker = null;
        clearTimeout(timer);
        dialog.close();
        dialog.remove();
        document.body.classList.remove('hb-ucs-qls-servicepoint-open');
        current()?.row.querySelector('button')?.focus({ preventScroll: true });
    }

    function sync() {
        const active = current();
        if (picker && picker.key !== active?.key) closePicker();
        if (selected && selected.key !== active?.key) selected = null;

        document.querySelectorAll(rateSelector).forEach(row => {
            const enabled = row === active?.row;
            row.classList.toggle('is-selected', enabled);
            const button = row.querySelector('.hb-qls-select');
            const status = row.querySelector('.hb-qls-status');
            button.hidden = !enabled;
            if (enabled) {
                button.id = 'qls_servicepoint_select_button';
                status.id = 'qls_servicepoint_select_label';
            } else {
                button.removeAttribute('id');
                status.removeAttribute('id');
            }
            const label = enabled && selected ? selected.name : '';
            if (status.textContent !== label) status.textContent = label;
        });

        let input = document.querySelector('form.checkout input[name="qls_servicepoint_code"]');
        if (!selected) {
            input?.remove();
        } else {
            if (!input) {
                input = document.createElement('input');
                input.type = 'hidden';
                input.name = input.id = 'qls_servicepoint_code';
                active.form.append(input);
            }
            input.value = selected.code;
        }
        return active;
    }

    function openPicker() {
        const active = sync();
        if (!active || picker) return;
        const { row, company, country, postcode, key } = active;
        if (!company || !/^[A-Z]{2}$/.test(country)) {
            row.querySelector('.hb-qls-status').textContent = !company
                ? 'De locatiekiezer is niet beschikbaar. Kies een andere verzendmethode of neem contact op.'
                : 'Kies eerst een land voor het bezorgadres.';
            return;
        }

        const url = new URL('/servicepoint/locator/' + country + '/', origin);
        url.searchParams.set('companyId', company);
        url.hash = 'postalcode=' + encodeURIComponent(postcode);
        const dialog = document.createElement('dialog');
        dialog.className = 'hb-qls-picker';
        dialog.setAttribute('aria-label', 'Selecteer een servicepunt');
        dialog.innerHTML = '<header><button type="button" class="hb-qls-retry">Kaart opnieuw laden</button>' +
            '<button type="button" class="hb-qls-close" aria-label="Sluit servicepuntkeuze">×</button></header>' +
            '<div role="status"></div>';
        const status = dialog.querySelector('[role="status"]');
        const state = { key, dialog };
        picker = state;

        function load() {
            clearTimeout(state.timer);
            state.frame?.remove();
            const frame = document.createElement('iframe');
            state.frame = frame;
            frame.id = 'qls_servicepoint_locator';
            frame.title = 'QLS servicepunten';
            status.textContent = 'Servicepunten laden…';
            function failed() {
                if (picker === state && state.frame === frame) {
                    status.textContent = 'De kaart reageert niet. Laad de kaart opnieuw of kies een andere verzendmethode.';
                }
            }
            state.timer = setTimeout(failed, 15000);
            frame.addEventListener('error', failed);
            // Browsers also fire load for some network errors. Keep retry available.
            frame.addEventListener('load', () => {
                if (picker !== state || state.frame !== frame) return;
                clearTimeout(state.timer);
                status.textContent = '';
            });
            frame.src = url.href;
            dialog.append(frame);
        }

        dialog.querySelector('.hb-qls-retry').addEventListener('click', load);
        dialog.querySelector('.hb-qls-close').addEventListener('click', closePicker);
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            closePicker();
        });
        dialog.addEventListener('click', event => {
            if (event.target === dialog) closePicker();
        });
        document.body.append(dialog);
        document.body.classList.add('hb-ucs-qls-servicepoint-open');
        dialog.showModal();
        load();
    }

    window.addEventListener('message', event => {
        if (!picker || event.origin !== origin || event.source !== picker.frame?.contentWindow) return;
        const data = event.data;
        if (data?.action !== 'qlsLocatorServicePointSelected') return;
        const code = data.servicepoint_code;
        const name = data.servicepoint?.name;
        if (typeof name !== 'string' || !name.trim() ||
            (typeof code !== 'string' && typeof code !== 'number') || !String(code).trim()) return;
        if (current()?.key !== picker.key) {
            sync();
            return;
        }
        selected = { key: picker.key, name: name.trim(), code: String(code).trim() };
        closePicker();
        sync();
    });

    // Capture the customer's choice before WooCommerce replaces the review.
    document.addEventListener('change', event => {
        if (event.target.matches(methodSelector)) {
            if (event.isTrusted && isServicePoint(event.target.value)) openPicker();
            else sync();
        } else if (event.target.matches('form.checkout [name$="_country"], form.checkout [name$="_postcode"], #ship-to-different-address-checkbox')) {
            sync();
        }
    }, true);
    document.addEventListener('click', event => {
        if (event.isTrusted && event.target.matches(methodSelector + '[type="radio"]:checked') &&
            isServicePoint(event.target.value)) {
            // Clicking a preselected rate does not emit another change.
            openPicker();
        } else if (event.target.closest(rateSelector + ' .hb-qls-select')) {
            event.preventDefault();
            openPicker();
        }
    });

    function init() {
        if (window.jQuery) window.jQuery(document.body).on('updated_checkout.hbQls', sync);
        sync();
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, { once: true });
    } else {
        init();
    }
})();
