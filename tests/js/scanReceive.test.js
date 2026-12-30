// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { awaitsReceiveLocation } from '../../resources/js/lib/scanning/receive.js';

const bin = { id: 7, code: 'A-01' };
const variant = { id: 3, sku: 'SHIRT-1-L', title: 'Large' };

test('a blind receipt asks for the location before a product', () => {
    assert.equal(awaitsReceiveLocation({ reference: null, location: null, variant: null }), true);
});

test('a blind receipt asks for the location before a variant too, since variants keep stock per bin', () => {
    assert.equal(awaitsReceiveLocation({ reference: null, location: null, variant }), true);
});

test('a blind receipt with its location scanned takes products and variants', () => {
    assert.equal(awaitsReceiveLocation({ reference: null, location: bin, variant: null }), false);
    assert.equal(awaitsReceiveLocation({ reference: null, location: bin, variant }), false);
});

test('a receipt against a purchase order never waits for a location', () => {
    const po = { type: 'purchase_order', id: 1, label: 'PO-1' };
    assert.equal(awaitsReceiveLocation({ reference: po, location: null, variant: null }), false);
    assert.equal(awaitsReceiveLocation({ reference: po, location: null, variant }), false);
});
