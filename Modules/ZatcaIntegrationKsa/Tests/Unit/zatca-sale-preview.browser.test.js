'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function mountedPreview({ status, rate, key = null }) {
    const fields = {
        sale_status: { name: 'sale_status', value: status },
        order_discount: { name: 'order_discount', value: '0' },
        coupon_discount: { name: 'coupon_discount', value: '0' },
        shipping_cost: { name: 'shipping_cost', value: '0' },
        service_charge: { name: 'service_charge', value: '0' },
        'tax_rate[]': { name: 'tax_rate[]', value: rate },
        grand_total: { name: 'grand_total', value: '100.00' },
    };
    const token = { name: 'zatca_sale_preview', value: '' };
    const message = { textContent: '' };
    const modalMessage = { textContent: '' };
    if (key !== null) { fields.idempotency_key = { name: 'idempotency_key', value: key }; }
    let reviewClick;
    let modalReviewClick;
    const form = {
        querySelector: selector => fields[selector.slice(7, -2)] || null,
        querySelectorAll: selector => selector === '[name="tax_rate[]"]' ? [fields['tax_rate[]']]
            : selector === '[data-zatca-result]' ? [message, modalMessage]
            : selector === '[data-zatca-review]' ? [
                { addEventListener: (_, callback) => { reviewClick = callback; } },
                { addEventListener: (_, callback) => { modalReviewClick = callback; } },
            ] : [],
        addEventListener() {},
        appendChild(field) { fields[field.name] = field; },
    };
    const panel = {
        dataset: { zatcaSalePreview: '/zatca-ksa/sales/preview' },
        closest: () => form,
        querySelector: selector => selector === '[name="zatca_sale_preview"]' ? token
            : selector === '[data-zatca-result]' ? message
                : { addEventListener: (_, callback) => { reviewClick = callback; } },
    };
    const context = {
        document: { readyState: 'complete', querySelectorAll: () => [panel], createElement: () => ({ value: '' }) },
        crypto: { randomUUID: () => '00000000-0000-4000-8000-000000000001' },
        FormData: class {
            constructor() { this.values = Object.entries(fields).map(([key, field]) => [key, field.value]); }
            has(key) { return this.values.some(([name]) => name === key); }
            entries() { return this.values; }
            append(key, value) { this.values.push([key, value]); }
        },
        AbortController,
        setTimeout,
        clearTimeout,
        URLSearchParams,
        fetch: async () => ({ ok: true, json: async () => ({ token: 'test-preview-token',
            expires_at: Math.floor(Date.now() / 1000) + 600,
            totals: { subtotal: '100.00', discount: '0.00', vat: '0.00', payable: '100.00' } }) }),
        Date,
        window: null,
    };
    context.window = context;
    const script = fs.readFileSync(path.resolve(__dirname, '../../../../public/js/zatca-sale-preview.js'), 'utf8');
    vm.runInNewContext(script, context);
    return { form, fields, token, message, modalMessage, review: () => reviewClick(),
        modalReview: () => modalReviewClick(),
        canSubmit: online => context.ZatcaSalePreview.canSubmit(form, online),
        allowsOfflineSync: serialized => context.ZatcaSalePreview.allowsOfflineSync(serialized) };
}

const zero = mountedPreview({ status: '1', rate: '0.00' });
assert.equal(zero.fields.idempotency_key.value, '00000000-0000-4000-8000-000000000001',
    'Add Sale receives a stable checkout key before review');
assert.equal(mountedPreview({ status: '1', rate: '15.00', key: 'pos-existing-key' }).fields.idempotency_key.value,
    'pos-existing-key', 'POS keeps its existing checkout key');
assert.equal(zero.canSubmit(true), false, '0% completed sale needs a server preview');
assert.match(zero.message.textContent, /Review the current ZATCA totals/);
assert.equal(zero.canSubmit(false), false, '0% completed sale cannot bypass review offline');
const ordinaryOnline = mountedPreview({ status: '1', rate: '15.00' });
assert.equal(ordinaryOnline.canSubmit(true), false,
    'Ordinary 15% completed sale needs an online review token too');
const ordinaryOffline = mountedPreview({ status: '1', rate: '15.00' });
assert.equal(ordinaryOffline.canSubmit(false), false,
    'Completed 15% Phase 2 sale cannot enter the browser offline queue');
assert.match(ordinaryOffline.message.textContent, /offline receipts cannot carry verified ZATCA fiscal evidence/);
assert.equal(mountedPreview({ status: '3', rate: '0.00' }).canSubmit(true), true,
    'A draft does not require the completed-sale review');
assert.equal(mountedPreview({ status: '3', rate: '0.00' }).canSubmit(false), true,
    'Drafts retain the existing offline behavior');
assert.equal(mountedPreview({ status: '2', rate: '15.00' }).canSubmit(false), false,
    'Non-draft pending status is not treated as safe offline');
assert.equal(zero.allowsOfflineSync('sale_status=1&grand_total=100'), false,
    'A previously queued completed sale must not auto-sync into Phase 2');
assert.equal(zero.allowsOfflineSync('sale_status=5&grand_total=100'), false,
    'A previously queued restaurant sale must not auto-sync into Phase 2');
assert.equal(zero.allowsOfflineSync('grand_total=100'), false,
    'Missing status fails closed during offline sync');
assert.equal(zero.allowsOfflineSync('sale_status=2&grand_total=100'), false,
    'A pending sale is not an offline draft');
assert.equal(zero.allowsOfflineSync('sale_status=3&grand_total=100'), true,
    'A draft can still sync from the browser queue');
(async () => {
    await ordinaryOnline.review();
    assert.equal(ordinaryOnline.canSubmit(true), true, 'An online reviewed 15% sale may submit');
    ordinaryOnline.fields.print_invoice = { name: 'print_invoice', value: 'on' };
    assert.equal(ordinaryOnline.canSubmit(true), false, 'Changing print options invalidates the old fingerprint');
    await ordinaryOnline.modalReview();
    assert.equal(ordinaryOnline.canSubmit(true), true, 'POS can re-review inside payment modal without reopening it');
    assert.equal(ordinaryOnline.modalMessage.textContent, ordinaryOnline.message.textContent,
        'Both review surfaces show the same server totals');
    await zero.review();
    assert.equal(zero.canSubmit(true), true, 'Reviewed sale is submittable');
    zero.fields.enable_installment = { name: 'enable_installment', value: '1' };
    zero.fields['installment_plan[name]'] = { name: 'installment_plan[name]', value: '12 Months' };
    assert.equal(zero.canSubmit(true), true, 'Submit-time installment metadata does not invalidate VAT review');
    zero.fields.grand_total.value = '101.00';
    assert.equal(zero.canSubmit(true), false, 'A real payable change still invalidates review');
    assert.equal(zero.token.value, '', 'Stale review token is cleared');
    assert.equal(zero.modalMessage.textContent, zero.message.textContent, 'Invalidation reaches both review surfaces');
    console.log('ZATCA zero-VAT and submit-time browser preview checks passed.');
})().catch(error => { console.error(error); process.exitCode = 1; });
