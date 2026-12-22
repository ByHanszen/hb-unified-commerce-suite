// Run with Node, Playwright Chromium and jquery installed. All iframe traffic is mocked.
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const assets = path.resolve(__dirname, '../../src/Modules/QLS/assets');
const js = fs.readFileSync(path.join(assets, 'hb-ucs-qls.js'), 'utf8');
const css = fs.readFileSync(path.join(assets, 'hb-ucs-qls.css'), 'utf8');
const jquery = fs.readFileSync(process.env.JQUERY_FILE || require.resolve('jquery'), 'utf8');
const origin = 'https://embed.pakketdienstqls.nl';
const choice = { action: 'qlsLocatorServicePointSelected', servicepoint_code: 'SP-01',
    servicepoint: { name: 'Spar <b>Heinenoord</b>' } };
function rates(id, selected = true, company = 'company-' + id) {
    return '<ul id="shipping_method" class="woocommerce-shipping-methods"><li><input class="shipping_method" name="shipping_method[0]" id="home" ' +
        'type="radio" value="flat_rate:1" ' + (selected ? '' : 'checked') + '></li>' +
        (id ? `<li><input class="shipping_method" id="pickup" type="radio" name="shipping_method[0]"
            value="qlssp:${id}" ${selected ? 'checked' : ''}><label for="pickup">PostNL</label>
            <span class="hb-qls-rate" data-company="${company}" data-package="0" data-rate="qlssp:${id}">
            <button type="button" class="hb-qls-select" hidden>Selecteer servicepunt</button>
            <span class="hb-qls-status" role="status">Laden</span></span></li>` : '') + '</ul>';
}
async function run(browser, late) {
    const page = await browser.newPage({ viewport: late ? {width: 390, height: 844} : {width: 1280, height: 800} });
    page.setDefaultTimeout(4000);
    const errors = [];
    let releaseSlowResponse;
    const slowResponse = new Promise(resolve => { releaseSlowResponse = resolve; });
    if (late) await page.clock.install();
    page.on('pageerror', error => errors.push(error.message));
    const checkout = `<!doctype html><html><head><style>${css}</style><script>${jquery}</script>
        ${late ? '' : '<script>' + js + '</script>'}</head><body>
        <form class="checkout">
        <input name="billing_country" value="NL"><input name="billing_postcode" value="3274 cd">
        <input type="checkbox" id="ship-to-different-address-checkbox">
        <input name="shipping_country" value="BE"><input name="shipping_postcode" value="1000">
        <div id="order_review">${rates(late ? 21 : null, late)}</div></form></body></html>`;
    await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.origin === 'https://shop.test') return route.fulfill({ contentType: 'text/html', body: checkout });
        if (late && url.origin === origin) await slowResponse;
        if (url.origin === origin) return route.fulfill({ contentType: 'text/html', body: '<p>QLS mock</p>' });
        return route.abort();
    });
    await page.goto('https://shop.test/checkout');
    if (late) await page.addScriptTag({ content: js });
    await page.addScriptTag({ content: js }); // Loading twice must not duplicate handlers.
    const refresh = html => page.evaluate(html => {
        document.querySelector('#order_review').innerHTML = html;
        window.jQuery(document.body).trigger('updated_checkout');
    }, html);
    const iframe = page.locator('#qls_servicepoint_locator');
    const button = page.locator('#qls_servicepoint_select_button');
    const code = page.locator('input[name=qls_servicepoint_code]');
    assert.equal(await iframe.count(), 0);
    if (!late) {
        await refresh(rates(20, false));
        assert.equal(await button.count(), 0);
    }
    await page.locator('label[for=pickup]').click();
    assert.equal(await iframe.count(), 1);
    const id = late ? 21 : 20;
    assert.equal(await iframe.getAttribute('src'), origin + '/servicepoint/locator/NL/?companyId=company-' + id + '#postalcode=3274CD');
    await refresh(rates(id));
    assert.equal(await iframe.count(), 1);
    await page.evaluate(({origin, choice}) => {
        window.dispatchEvent(new MessageEvent('message', {origin, source: window, data: choice}));
        window.dispatchEvent(new MessageEvent('message', {origin: 'https://other.test',
            source: document.querySelector('iframe').contentWindow, data: choice}));
    }, {origin, choice});
    assert.equal(await code.count(), 0);
    if (late) {
        await page.clock.fastForward(16000);
        assert.match(await page.locator('dialog [role=status]').textContent(), /reageert niet/);
        releaseSlowResponse();
    }
    await page.locator('.hb-qls-retry').click();
    assert.equal(await iframe.count(), 1);
    await page.frameLocator('iframe').getByText('QLS mock').waitFor();
    await page.frames().find(frame => frame.url().startsWith(origin)).evaluate(
        data => parent.postMessage(data, 'https://shop.test'), choice);
    await code.waitFor({state: 'attached'});
    assert.equal(await iframe.count(), 0);
    await refresh(rates(id));
    assert.equal(await code.inputValue(), 'SP-01');
    assert.equal(await page.locator('.hb-qls-status').textContent(), choice.servicepoint.name);
    assert.equal(await page.locator('.hb-qls-status b').count(), 0);
    assert.equal(await button.count(), 1);
    await button.click();
    await page.keyboard.press('Escape');
    await iframe.waitFor({state: 'detached'});
    assert.equal(await code.inputValue(), 'SP-01');
    await refresh(rates(id === 20 ? 21 : 20));
    assert.equal(await code.count(), 0);
    assert.equal(await iframe.count(), 0);
    await page.check('#ship-to-different-address-checkbox');
    await button.click();
    assert.match(await iframe.getAttribute('src'), /\/BE\/.*#postalcode=1000$/);
    await page.locator('.hb-qls-close').click();
    await page.click('#home');
    assert.equal(await button.count(), 0);
    await refresh(rates(id, true, ''));
    await button.click();
    assert.equal(await iframe.count(), 0);
    assert.match(await page.locator('.hb-qls-status').textContent(), /niet beschikbaar/);
    await refresh(rates(id, false).replaceAll('qlssp:' + id, 'qlssp'));
    await page.click('#pickup');
    assert.equal(await iframe.count(), 1, 'free service point without instance suffix');
    await page.locator('.hb-qls-close').click();
    assert.deepEqual(errors, []);
    await page.close();
    console.log('Passed:', late ? 'mobile, delayed initialization, preselected rate' : 'desktop, rate added via AJAX');
}
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH });
    try {
        await run(browser, false);
        await run(browser, true);
        await require('./layout.cjs')(browser, { css, js, jquery, origin, rates });
        await require('./elementor.cjs')(browser, { css, js, jquery, origin });
        await require('../checkout/browser.cjs')(browser);
    } finally { await browser.close(); }
})().catch(err => { console.error(err); process.exitCode = 1; });
