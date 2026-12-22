// Real DOM fragment replacement and input events, with the network disabled.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const jquery = fs.readFileSync(process.env.JQUERY_FILE || require.resolve('jquery'), 'utf8');
const source = fs.readFileSync(path.join(__dirname, '../../src/Modules/CheckoutGuard/assets/hb-ucs-guard.js'), 'utf8');
const config = {
    pickup: true, explicit: true, changes: true, health: true, warning: true, enforce: true,
    price: true, address: true, location: 'Teststraat 1', changed: 'Wijziging', accept: 'Akkoord',
    confirm: 'Bevestig', only: 'Alleen afhalen', pickup_message: 'Afhalen', priceFormat: 'EUR',
    retry: 'Opnieuw', loading: 'Laden', pairs_enabled: true, pairs: { home: 'free' }
};
function pack(selected, scope = 'one', sole = false) {
    const rates = {};
    for (const id of sole ? ['pickup'] : ['home', 'pickup', 'free']) {
        const pickup = id === 'pickup';
        rates[id] = { id, pickup, check: pickup, label: id, token: id + scope, cost: id === 'home' ? '5.95' : '0.00' };
    }
    return { selected, index: '0', rates, scope, zone: 'NL' };
}
async function run(browser, mobile) {
    const page = await browser.newPage({ viewport: mobile ? { width: 360, height: 780 } : { width: 1280, height: 800 } });
    page.setDefaultTimeout(4000);
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.setContent('<form class="checkout"><div id="review"></div></form>');
    await page.addScriptTag({ content: jquery });
    await page.evaluate(cfg => { window.hbUcsShipping = { config: JSON.stringify(cfg) }; }, config);
    const refresh = data => page.evaluate(item => {
        const review = document.getElementById('review');
        const entries = Object.keys(item.rates);
        review.innerHTML = entries.map(id =>
            '<input type="' + (entries.length === 1 ? 'hidden' : 'radio') + '" name="shipping_method[0]" value="' +
            id + '" ' + (id === item.selected ? 'checked' : '') + '>').join('') + '<div data-hb-rates></div>';
        review.lastChild.dataset.hbRates = JSON.stringify([item]);
        window.jQuery(document.body).trigger('updated_checkout');
    }, data);
    if (mobile) await refresh(pack('pickup', 'one', true));
    await page.addScriptTag({ content: source });
    await page.addScriptTag({ content: source });
    const field = page.locator('[name=hb_ucs_shipping]');
    await field.waitFor({ state: 'attached' });
    assert.equal(await field.count(), 1);
    const proof = async () => JSON.parse(await field.inputValue())['0'];
    const submit = () => page.evaluate(() => window.jQuery('form').triggerHandler('checkout_place_order') !== false);
    const checkbox = page.getByRole('checkbox');
    await refresh(pack('home'));
    assert.equal(await submit(), false);
    await page.locator('input[value=home]').click();
    assert.equal((await proof()).id, 'home');
    await refresh(pack('free', 'two'));
    assert.equal((await proof()).id, 'free');
    await refresh(pack('home', 'three'));
    assert.equal(await proof(), undefined);
    await page.getByRole('button', { name: 'Bevestig' }).click();
    assert.equal(await submit(), true);
    await refresh(pack('pickup', 'four', true));
    assert.equal(await page.getByText('Alleen afhalen').count(), 1);
    assert.equal(await submit(), false);
    await checkbox.check();
    assert.equal((await proof()).pickup, true);
    await refresh(pack('pickup', 'four', true));
    assert.equal(await checkbox.isChecked(), true);
    await refresh(pack('pickup', 'five', true));
    assert.equal(await checkbox.isChecked(), false);
    await checkbox.check();
    await checkbox.uncheck();
    assert.equal(await submit(), false);
    await refresh(pack('home'));
    await page.locator('input[value=pickup]').check();
    assert.equal(await checkbox.isChecked(), false);
    await page.evaluate(() => window.jQuery(document.body).trigger('update_checkout'));
    assert.equal(await submit(), false);
    await refresh(pack('home'));
    await page.locator('input[value=home]').click();
    assert.equal(await submit(), true);
    assert.deepEqual(errors, []);
    await page.close();
    console.log('Shipping guard passed', mobile ? 'mobile' : 'desktop');
}

async function blocks(browser) {
    const page = await browser.newPage();
    await page.setContent('<div id="slot"></div>');
    await page.evaluate(({ cfg, value }) => {
        window.hbUcsShipping = { config: JSON.stringify({ ...cfg, block: true }) };
        const checkout = {
            setExtensionData: (ns, data) => { window.proof = JSON.parse(data.proof || '{}'); },
            getCartData: () => ({ extensions: { 'hb-ucs': { packages: JSON.stringify(window.cart) } } }),
            isCustomerDataUpdating: () => false, isAddressFieldsForShippingRatesUpdating: () => false
        };
        window.cart = [value];
        window.wp = {
            plugins: { registerPlugin: (name, opts) => { window.paint = opts.render; window.paint(); } },
            element: { createElement: fn => typeof fn === 'function' && fn(), useEffect: fn => fn(),
                useRef: () => ({ current: document.querySelector('#slot') }) },
            data: { useSelect: fn => fn(() => checkout), dispatch: () => checkout }
        };
        window.wc = { wcBlocksData: {}, blocksCheckout: { ExperimentalOrderMeta: () => {} } };
    }, { cfg: config, value: pack('pickup', 'one', true) });
    await page.addScriptTag({ content: source });
    assert.deepEqual(await page.evaluate(() => window.proof), {});
    await page.getByRole('checkbox').check({timeout:3000});
    assert.equal(await page.evaluate(() => window.proof[0].pickup), true);
    await page.evaluate(value => { window.cart = [value]; window.paint(); }, pack('home'));
    assert.deepEqual(await page.evaluate(() => window.proof), {});
    await page.close();
    console.log('Block checkout bridge passed');
}
module.exports = async browser => {
    await run(browser, false);
    await run(browser, true);
    await blocks(browser);
};
