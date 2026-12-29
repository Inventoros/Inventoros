// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { validationMessage } from '../../resources/js/lib/validationMessage.js';

const refused = (data) => ({ response: { status: 422, data } });

test('a refused request shows the first field error', () => {
    assert.equal(validationMessage(refused({
        message: 'Kit KIT-1 has no components. (and 1 more error)',
        errors: { 'items.0.product_id': ['Kit KIT-1 has no components.'], 'items.1.product_variant_id': ['Choose an active variant belonging to this product.'] },
    })), 'Kit KIT-1 has no components.');
});

test('a refused request without field errors shows its message', () => {
    assert.equal(validationMessage(refused({ message: 'The selected warehouse is inactive.' })), 'The selected warehouse is inactive.');
    assert.equal(validationMessage(refused({ message: 'Nope', errors: { items: [] } })), 'Nope');
});

test('a refused request with nothing to say falls back', () => {
    assert.equal(validationMessage(refused({})), null);
    assert.equal(validationMessage(refused({ message: '  ' })), null);
    assert.equal(validationMessage({ response: { status: 422 } }), null);
});

test('other failures fall back to the caller\'s own text', () => {
    assert.equal(validationMessage({ response: { status: 500, data: { message: 'Server Error' } } }), null);
    assert.equal(validationMessage({ response: { status: 403, data: { message: 'This action is unauthorized.' } } }), null);
    assert.equal(validationMessage(new Error('Network Error')), null);
    assert.equal(validationMessage(undefined), null);
});

test('the order planner shows the server\'s reason for a refused plan', () => {
    const source = readFileSync(new URL('../../resources/js/Components/OrderFulfillmentPlanner.vue', import.meta.url), 'utf8');
    assert.match(source, /validationMessage\(failure\) \?\? t\('orderPlanning\.failed'\)/);
});
