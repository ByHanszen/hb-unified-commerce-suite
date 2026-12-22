"""End-to-end tests for the disposable localhost fixture. Never point at a real store."""
import html
import http.cookiejar
import json
import re
import sys
import urllib.parse
import urllib.request

BASE = 'http://127.0.0.1:8951/'
# This fixture uses plain permalinks and a local-only, offline test gateway.
product, classic, block, home, pickup = sys.argv[1:6]
address = dict(country='NL', city='Rotterdam', postcode='3011 AA', address_1='Teststraat 1',
               first_name='Local', last_name='Test', phone='0101234567', email='test@example.org')


class LocalOnly(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        assert newurl.startswith(BASE), 'Non-local redirect'
        return super().redirect_request(req, fp, code, msg, headers, newurl)


class Store:
    def __init__(self):
        self.client = urllib.request.build_opener(urllib.request.ProxyHandler({}), LocalOnly(),
                                                 urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.nonce = ''
        self.call('?add-to-cart=' + product)

    def call(self, path, data=None, api=False, expected=200):
        headers = {}
        if api:
            path = '?rest_route=/wc/store/v1/' + path
            headers = {'Content-Type': 'application/json', 'Nonce': self.nonce}
        if data is not None:
            data = (json.dumps(data) if api else urllib.parse.urlencode(data)).encode()
        try:
            result = self.client.open(urllib.request.Request(BASE + path, data, headers), timeout=30)
        except urllib.error.HTTPError as error:
            result = error
        raw = result.read().decode()
        assert result.status == expected, (path, result.status, raw[:550])
        self.nonce = result.headers.get('Nonce', self.nonce)
        if api or 'wc-ajax' in path or 'page_id' in path:
            assert 'no-store' in result.headers.get('Cache-Control', ''), path
        return json.loads(raw) if api or 'wc-ajax' in path else raw


def proof(pack, rate, accept=True):
    return json.dumps({'0': dict(token=pack['rates'][rate]['token'], id=rate, explicit=True, pickup=accept)})


def legacy(store, method):
    page = store.call('?page_id=' + classic)
    assert 'hb-ucs-guard.js' in page
    for script in ('jquery-core-js', 'wc-checkout-js', 'hb-ucs-guard-js', 'hb-ucs-guard-js-extra'):
        tag = re.search(r'<script[^>]+id=["\']' + script + r'["\'][^>]*>', page)[0]
        assert 'data-no-defer="1"' in tag and 'data-no-optimize="1"' in tag, tag
        assert 'data-cfasync="false"' in tag and (' src=' not in tag or tag.index('data-cfasync') < tag.index(' src='))
    nonce = re.search(r'name="woocommerce-process-checkout-nonce" value="([^"]+)', page)[1]
    review = re.search(r'"update_order_review_nonce"\s*:\s*"([^"]+)', page)[1]
    data = {'billing_' + key: val for key, val in address.items()}
    data.update({'shipping_method[0]': method, 'payment_method': 'bacs',
                 'woocommerce-process-checkout-nonce': nonce, 'terms': '1'})
    payload = dict(security=review, post_data=urllib.parse.urlencode(data), country='NL', city=address['city'],
                   postcode=address['postcode'], address=address['address_1'], s_country='NL',
                   s_city=address['city'], s_postcode=address['postcode'], s_address=address['address_1'])
    payload['shipping_method[0]'] = method
    response = store.call('?wc-ajax=update_order_review', payload)
    markup = response['fragments']['.woocommerce-checkout-review-order-table']
    pack = json.loads(html.unescape(re.search(r'data-hb-rates="([^"]+)', markup)[1]))[0]
    assert pack['selected'] == method, pack
    return data, pack


def classic_tests():
    store = Store()
    data, pack = legacy(store, pickup)
    assert pack['rates'][pickup]['check']
    other = Store()
    other_data, other_pack = legacy(other, home)
    for bad in ['', '[]', proof(pack, home), proof(pack, pickup, False), proof(other_pack, pickup)]:
        result = store.call('?wc-ajax=checkout', dict(data, hb_ucs_shipping=bad))
        assert result['result'] == 'failure' and 'verzendkeuze' in result['messages'], result
    stale = dict(data, hb_ucs_shipping=proof(pack, pickup), billing_postcode='3012 AA')
    result = store.call('?wc-ajax=checkout', stale)
    assert result['result'] == 'failure' and 'verzendkeuze' in result['messages'], result
    print('Classic: missing, wrong, unchecked, cross-session and stale address rejected', flush=True)
    for shop, rate in [(store, pickup), (other, home)]:
        data, pack = legacy(shop, rate)
        result = shop.call('?wc-ajax=checkout', dict(data, hb_ucs_shipping=proof(pack, rate)))
        assert result['result'] == 'success', result
        print('Classic: offline order accepted', rate, flush=True)


def blocks_tests():
    for method in (pickup, home):
        shop = Store()
        page = shop.call('?page_id=' + block)
        assert 'hb-ucs-guard.js' in page and 'wc-blocks-checkout' in page
        shop.call('cart', api=True)
        payload = {'billing_address': address, 'shipping_address': {k: v for k, v in address.items() if k != 'email'}}
        shop.call('cart/update-customer', payload, True)
        cart = shop.call('cart/select-shipping-rate', {'package_id': 0, 'rate_id': method}, True)
        pack = json.loads(cart['extensions']['hb-ucs']['packages'])[0]
        assert pack['selected'] == method, pack
        payload['payment_method'] = 'bacs'
        for bad in ['', proof(pack, home if method == pickup else pickup)]:
            payload['extensions'] = {'hb-ucs': {'proof': bad}}
            result = shop.call('checkout', payload, True, 409)
            assert result['code'] == 'hb_ucs_shipping', result
        payload['extensions'] = {'hb-ucs': {'proof': proof(pack, method)}}
        result = shop.call('checkout', payload, True)
        assert result['order_id'] and result['payment_result']['payment_status'] == 'success', result
        print('Store API: missing and mismatch blocked, valid offline order accepted', method, flush=True)


if __name__ == '__main__':
    if sys.argv[-1] == 'blocks':
        blocks_tests()
    else:
        classic_tests()
