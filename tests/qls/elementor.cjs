// Relevant checkout rules measured on both shops. Keep this CSS in the tests only.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const markup = execFileSync('php', [path.join(__dirname, 'checkout.php'), '--render'], {encoding: 'utf8'});

const common = `
    .woocommerce button.button {
        color: #515151; background-color: #e9e6ed; font-weight: 700;
        padding: .618em 1em; border: 0; border-radius: 3px;
    }
    .woocommerce button.button.alt { background-color: #7f54b3; color: white }
    .woocommerce button.button.alt:hover { background-color: #7249a4; color: white }
    button, [type=button] {
        background-color: transparent; border: 1px solid #c36; color: #c36;
        padding: .5rem 1rem; border-radius: 3px; white-space: nowrap;
    }
    button:hover, button:focus, [type=button]:hover, [type=button]:focus {
        color: white; background-color: #c36;
    }
`;
const lekkers = `
    .elementor-kit-2460 { --e-global-color-primary: #173F2E; --e-global-color-8a221aa: #FFFCF8 }
    .elementor-kit-2460 button {
        background-color: var(--e-global-color-primary); color: white;
        border: 1px solid var(--e-global-color-primary); border-radius: 20px; padding: 15px;
    }
    .elementor-kit-2460 button:hover, .elementor-kit-2460 button:focus {
        background-color: var(--e-global-color-8a221aa); color: var(--e-global-color-primary);
        border: 1px solid var(--e-global-color-primary); border-radius: 20px;
    }
`;
const branders = `
    .elementor-kit-60 button { color: white; border-radius: 3px }
    body.woocommerce-checkout #shipping_method #qls_servicepoint_select_button,
    body.woocommerce-checkout #shipping_method #qls_servicepoint_select_label { display:none !important }
    body.woocommerce-checkout.hb-servicepoint-method-selected #shipping_method #qls_servicepoint_select_button {
        display:block !important; padding:12px 18px !important; min-height:44px !important;
        background-color:#9b5a3f !important; color:white !important; border:1px solid #f3e7d4 !important;
        border-radius:25px !important; font-size:15px !important; font-weight:500 !important;
        line-height:1.3 !important; white-space:normal !important; overflow-wrap:normal !important;
    }
    body.woocommerce-checkout.hb-servicepoint-method-selected #shipping_method #qls_servicepoint_select_button:hover,
    body.woocommerce-checkout.hb-servicepoint-method-selected #shipping_method #qls_servicepoint_select_button:focus {
        background-color:#9b5a3f !important; color:white !important; filter:brightness(.94) !important;
        border-color:#f3e7d4 !important;
    }
`;

const white = 'rgb(255, 255, 255)';
const green = 'rgb(23, 63, 46)';
const brown = 'rgb(155, 90, 63)';

async function appearance(button) {
    return button.evaluate(b => {
        const s = getComputedStyle(b);
        return [s.backgroundColor, s.color, s.borderRadius, s.padding, s.filter];
    });
}

module.exports = async function(browser, {css, js, jquery, origin}) {
    for (const {kit, name, theme, normal, active} of [
        {kit:2460, name:'Hoeksch Lekkers', theme:lekkers,
            normal:[green, white, '20px', '15px', 'none'],
            active:['rgb(255, 252, 248)', green, '20px', '15px', 'none']},
        {kit:60, name:'Hoeksche Branders', theme:branders,
            normal:[brown, white, '25px', '12px 18px', 'none'],
            active:[brown, white, '25px', '12px 18px', 'brightness(0.94)']}
    ]) {
        for (const [width, row] of [[390, kit === 60 ? 311 : 309], [1280, kit === 60 ? 464 : 479]]) {
            const mobile = width === 390;
            const msg = name + ' ' + width + 'px';
            const page = await browser.newPage({viewport:{width,height:844},isMobile:mobile,hasTouch:mobile});
            page.setDefaultTimeout(5000);
            const html = `<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
                <style>${common} ${theme} ${css}
                    * {box-sizing:border-box}
                    ul {padding:0; width:${row}px; margin:30px auto}
                    li {display:grid; grid-template-columns:${kit === 60 ? 22 : 18}px minmax(0,1fr); gap:8px}
                </style><script>${jquery}</script><script>${js}</script>
                <body class="woocommerce-checkout hb-servicepoint-method-selected elementor-kit-${kit}">
                <div class="woocommerce"><form class="checkout woocommerce-checkout">
                <input type="hidden" name="billing_country" value="NL"><input type="hidden" name="billing_postcode" value="3274 AC">
                <ul id="shipping_method"><li><input class="shipping_method" type="radio" name="shipping_method[0]"
                value="qlssp:21" id="rate" checked><label for="rate">Afhalen op servicepunt</label>${markup}</li></ul>
                <button class="button alt" type="button" id="control">WooCommerce</button></form></div>`;
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin === 'https://shop.test') return route.fulfill({contentType:'text/html',body:html});
                if (url.origin === origin) return route.fulfill({contentType:'text/html',body:'<p>QLS mock</p>'});
                return route.abort();
            });
            await page.goto('https://shop.test/checkout');
            const button = page.locator('#qls_servicepoint_select_button');
            await button.waitFor();
            assert.equal((await appearance(page.locator('#control')))[0], 'rgb(127, 84, 179)', msg + ' WooCommerce control');
            assert.deepEqual(await appearance(button), normal, msg + ' default');
            assert.equal((await button.boundingBox()).width, row, msg + ' full width');
            if (!mobile) {
                await button.hover();
                assert.deepEqual(await appearance(button), active, msg + ' hover');
                await page.mouse.move(1,1);
            }
            await page.locator('#rate').focus();
            await page.keyboard.press('Tab');
            assert.equal(await button.evaluate(b => b.matches(':focus')), true, msg + ' keyboard');
            assert.deepEqual(await appearance(button), active, msg + ' focus');
            if (mobile) await button.tap();
            else await button.press('Enter');
            await page.frameLocator('iframe').getByText('QLS mock').waitFor();
            await page.keyboard.press('Escape');
            await page.locator('dialog').waitFor({state:'detached'});
            await page.evaluate(fragment => {
                document.querySelector('.hb-qls-rate').outerHTML = fragment;
                window.jQuery(document.body).trigger('updated_checkout');
            }, markup);
            await page.mouse.move(1,1);
            await page.locator('#rate').focus();
            assert.deepEqual(await appearance(button), normal, msg + ' after AJAX');
            if (kit === 2460) {
                await page.evaluate(() => document.body.style.setProperty('--e-global-color-primary','#124578'));
                assert.equal((await appearance(button))[0], 'rgb(18, 69, 120)', msg + ' live Elementor variable');
            }
            console.log('Elementor passed', msg, normal[0], mobile ? 'tap' : 'hover and Enter', 'focus and AJAX');
            await page.close();
        }
    }
};
