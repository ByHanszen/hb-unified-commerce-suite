// Test the actual WP theme, WooCommerce scripts, Store API and server markup on a disposable shop.
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const [product, pageId, kind] = process.argv.slice(2);
const base = 'http://127.0.0.1:8951/';
(async () => {
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM_PATH});
    try {
        for (const width of [390, 1280]) {
            const page = await browser.newPage({viewport: {width, height: 840}});
            page.setDefaultTimeout(15000);
            page.on('pageerror', e => console.error(e.message));
            await page.route('**/*', route => route.request().url().startsWith(base) ? route.continue() : route.abort());
            await page.goto(base + '?add-to-cart=' + product);
            await page.goto(base + '?page_id=' + pageId);
            const panel = page.locator('.hb-ucs-panel:visible').first();
            await panel.waitFor().catch(async error => {
                console.error('Checkout availability', await page.evaluate(() => ({
                    form: !!document.querySelector('form.checkout'), block: !!document.querySelector('.wc-block-checkout'),
                    guard: !!window.hbUcsShipping?.started, slot: !!window.wc?.blocksCheckout?.ExperimentalOrderMeta,
                    packages: !!window.wp?.data?.select('wc/store/cart')?.getCartData()?.extensions?.['hb-ucs']
                })));
                throw error;
            });
            if (kind === 'classic') {
                const pickup = page.locator('input[name="shipping_method[0]"][value^="local_pickup:"]');
                await pickup.check();
                await page.waitForFunction(() => window.jQuery.active === 0);
                const box = panel.getByRole('checkbox');
                await box.check();
                const proof = JSON.parse(await page.locator('[name=hb_ucs_shipping]').inputValue());
                assert.equal(proof[0].pickup, true);
                await box.uncheck();
                assert.equal(await page.locator('[name=hb_ucs_shipping]').inputValue(), '{}');
            } else {
                await panel.getByRole('button', {name:'Verzendkeuze bevestigen'}).click();
                await page.waitForFunction(() => {
                    const data = window.wp.data.select(window.wc.wcBlocksData.checkoutStore).getExtensionData();
                    return JSON.parse(data?.['hb-ucs']?.proof || '{}')[0]?.explicit === true;
                });
            }
            console.log('WP checkout controls passed', kind, width);
            await page.close();
        }
    } finally { await browser.close(); }
})().catch(err => {console.error(err); process.exitCode = 1;});
