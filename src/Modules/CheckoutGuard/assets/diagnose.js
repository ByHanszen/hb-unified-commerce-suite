(() => {
    const button = document.getElementById('hb-check-shipping');
    if (!button) return;
    button.addEventListener('click', async () => {
        const result = document.getElementById('hb-check-result');
        result.textContent = '';
        button.disabled = true;
        for (const [name, url] of Object.entries(button.dataset)) {
            try {
                if (new URL(url).origin !== location.origin) throw new Error('Controleer het domein.');
                const response = await fetch(url, { credentials: 'same-origin', signal: AbortSignal.timeout(10000) });
                const text = await response.text();
                const headers = ['x-litespeed-cache', 'cf-cache-status', 'cache-control'].map(h =>
                    [h, response.headers.get(h)]).filter(([, v]) => v);
                result.textContent += [name, response.status, response.redirected ? 'omgeleid (controleer met een gevulde winkelwagen)' : '',
                    ...headers.map(([h, v]) => h + ' = ' + v),
                    headers.some(([, v]) => /\bhit\b/i.test(v)) ? 'LET OP · cache-hit' : '',
                    /hb-ucs-guard\.js/.test(text) ? 'Controlescript aanwezig' : 'Controlescript niet gevonden',
                    /checkout(\.min)?\.js|checkout-frontend/.test(text) ? 'Checkout-script gevonden' : ''
                ].filter(Boolean).join(' · ') + '\n';
            } catch (error) {
                result.textContent += name + ' · ' + error.message + '\n';
            }
        }
        button.disabled = false;
    });
})();
