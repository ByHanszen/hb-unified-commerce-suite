// Isolated checkout fragments. Grid tracks and widths measured on both shops.
// No production traffic, real customer data or calls to the QLS provider.
const assert = require('node:assert/strict');

const shops = [
    { name: 'Hoeksche Branders', radio: 22, gap: 8, font: 14,
        widths: [[320, 241], [390, 311], [768, 576], [1280, 464], [1440, 464], [1920, 464]] },
    { name: 'Hoeksch Lekkers', radio: 18, gap: 6, font: 16,
        widths: [[320, 239], [390, 309], [767, 687], [1280, 479], [1440, 549], [2133, 618]] }
];

// Reproduce the theme's radio grid and the existing colours, padding and empty state.
// The plugin wrapper used to land in the first track below the radio.
function theme(shop) {
    return `
        * { box-sizing: border-box }
        body { margin: 0; font: ${shop.font}px/${shop.font === 16 ? 1.5 : 1.35} Roboto, sans-serif }
        ul#shipping_method { padding: 0; margin: auto; list-style: none }
        #shipping_method li { display: grid; align-items: start; margin-bottom: 10px;
            grid-template-columns: ${shop.radio}px minmax(0, 1fr); column-gap: ${shop.gap}px }
        #shipping_method input { margin: 0; width: 100% }
        #shipping_method label { min-width: 0; overflow-wrap: anywhere }
        .hb-qls-rate { display: block }
        #qls_servicepoint_select_button, #qls_servicepoint_select_label {
            display: block; grid-column: 1 / -1; margin: 8px 0 0; text-align: center;
            max-width: 100%; min-width: 0; overflow-wrap: normal; border-radius: 22px;
        }
        #qls_servicepoint_select_button { font: 15px/1.3 sans-serif; color: white;
            background: #9b5a3f; padding: 12px 18px; border: 1px solid transparent }
        #qls_servicepoint_select_label { font: 14px/1.4 sans-serif; background: #f3e7d4; padding: 8px 12px }
        #qls_servicepoint_select_label:empty { display: none }
    `;
}

async function measure(page) {
    return page.locator('.hb-qls-rate').evaluate(wrapper => {
        const rect = element => {
            const { x, y, width, height } = element.getBoundingClientRect();
            return { x, y, width, height };
        };
        function control(element) {
            const bounds = rect(element);
            const range = document.createRange();
            range.selectNodeContents(element);
            const lines = Array.from(range.getClientRects());
            return {
                ...bounds, colour: getComputedStyle(element).backgroundColor, lines: lines.length,
                fits: lines.length > 0 && lines.every(r =>
                    r.left >= bounds.x - 1 && r.right <= bounds.x + bounds.width + 1 &&
                    r.top >= bounds.y - 1 && r.bottom <= bounds.y + bounds.height + 1)
            };
        }
        const li = wrapper.parentElement;
        return { row: rect(li), wrapper: rect(wrapper), radio: rect(li.querySelector('input')),
            label: rect(li.querySelector('label')), other: rect(li.previousElementSibling),
            button: control(wrapper.querySelector('button')), status: control(wrapper.querySelector('[role=status]')),
            overflow: document.documentElement.scrollWidth > innerWidth };
    });
}

function checkLayout(data, baseline, message) {
    const { row, wrapper, button, status, label } = data;
    for (const [part, box] of Object.entries({wrapper, button, status})) {
        assert.ok(Math.abs(box.x - row.x) <= 1 && Math.abs(box.width - row.width) <= 1,
            message + ' ' + part + ' must span both tracks: ' + JSON.stringify(box));
    }
    assert.ok(button.y >= label.y + label.height && status.y >= button.y + button.height, message + ' overlap');
    assert.ok(button.fits && status.fits && !data.overflow, message + ' text outside background');
    assert.equal(button.colour, baseline.button.colour);
    assert.equal(status.colour, baseline.status.colour);
    for (const key of ['radio', 'label', 'other']) assert.deepEqual(data[key], baseline[key], message + ' ' + key);
}

module.exports = async function(browser, {css, js, jquery, origin, rates}) {
    const fragment = rates(21).replace('>PostNL</label>', '>Afhalen op PostNL servicepunt: € 5,95</label>');
    for (const shop of shops) {
        for (const [width, available] of shop.widths) {
            const mobile = width < 768;
            const page = await browser.newPage({ viewport: {width, height: 844}, isMobile: mobile, hasTouch: mobile });
            page.setDefaultTimeout(5000);
            const errors = [];
            page.on('pageerror', e => errors.push(e.message));
            const html = `<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
                <style>${theme(shop)} #shipping_method {width:${available}px}</style>
                <script>${jquery}</script><script>${js}</script>
                <form class="checkout woocommerce-checkout">
                <input type="hidden" name="billing_country" value="NL">
                <input type="hidden" name="billing_postcode" value="3274 AC">
                <div id="order_review">${fragment}</div></form>`;
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin === 'https://shop.test') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
                if (url.origin === origin) return route.fulfill({ contentType: 'text/html', body: '<p>QLS mock</p>' });
                return route.abort();
            });
            await page.goto('https://shop.test/checkout');
            const button = page.locator('#qls_servicepoint_select_button');
            const status = page.locator('#qls_servicepoint_select_label');
            const choose = async name => {
                if (mobile) await button.tap();
                else await button.click();
                await page.frameLocator('iframe').getByText('QLS mock').waitFor();
                await page.frames().find(f => f.url().startsWith(origin)).evaluate(name =>
                    parent.postMessage({action: 'qlsLocatorServicePointSelected', servicepoint_code: 'TEST',
                        servicepoint: {name}}, 'https://shop.test'), name);
                await page.locator('dialog').waitFor({state:'detached'});
                assert.equal(await status.textContent(), name);
            };
            const msg = shop.name + ' ' + width + 'px';
            const label = page.locator('label[for=pickup]');
            const rateText = 'Afhalen op PostNL servicepunt: € 5,95';
            assert.equal(await label.textContent(), rateText);
            assert.equal(await status.isVisible(), false);
            await choose('Primera Carnisse Veste');
            const before = await measure(page);
            assert.equal(before.wrapper.width, shop.radio, msg + ' reproduce original narrow track');
            assert.ok(!before.button.fits && !before.status.fits, msg + ' reproduce original overflow');
            await page.addStyleTag({content:css});
            const after = await measure(page);
            checkLayout(after, before, msg);
            assert.equal(after.button.width, available);
            await choose('PostNL pakketautomaat ' + 'Winkelcentrum'.repeat(7));
            await page.evaluate(html => {
                document.querySelector('#order_review').innerHTML = html;
                window.jQuery(document.body).trigger('updated_checkout');
            }, fragment);
            assert.equal(await label.textContent(), rateText);
            const long = await measure(page);
            checkLayout(long, before, msg + ' AJAX');
            assert.ok(long.status.lines >= 2, msg + ' long name must wrap');
            assert.equal(await page.locator('[name=qls_servicepoint_code]').inputValue(), 'TEST');
            await page.locator('#home').check();
            assert.equal(await page.locator('.hb-qls-rate').isVisible(), false);
            assert.equal(await page.locator('[name=qls_servicepoint_code]').count(), 0);
            assert.deepEqual(errors, []);
            console.log('QLS layout passed', msg, 'button', before.button.width, '->', after.button.width,
                'status', before.status.width, '->', after.status.width);
            await page.close();
        }
    }
};
