// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { transferFormFromPrefill } from '../../resources/js/lib/transferPrefill.js';

test('a new transfer starts blank without a suggestion', () => {
    assert.deepEqual(transferFormFromPrefill(null), {
        from_location_id: '', to_location_id: '', notes: '',
        items: [{ product_id: '', product_variant_id: '', quantity: 1, notes: '' }],
    });
});

test('a suggested transfer fills in both ends and the line', () => {
    const form = transferFormFromPrefill({ from_location_id: 4, to_location_id: 9, product_id: 12, product_variant_id: 30, quantity: 5 });

    assert.equal(form.from_location_id, 4);
    assert.equal(form.to_location_id, 9);
    assert.deepEqual(form.items, [{ product_id: 12, product_variant_id: 30, quantity: 5, notes: '' }]);
});

test('a suggestion for a product without variants leaves the variant blank', () => {
    const form = transferFormFromPrefill({ from_location_id: 4, to_location_id: 9, product_id: 12, product_variant_id: null, quantity: 2 });

    assert.equal(form.items[0].product_variant_id, '');
});

test('the transfer form loads the source stock as soon as it opens', () => {
    const source = readFileSync(new URL('../../resources/js/Pages/StockTransfers/Create.vue', import.meta.url), 'utf8');

    assert.match(source, /useForm\(transferFormFromPrefill\(props\.prefill\)\)/);
    assert.match(source, /watch\(\(\) => form\.from_location_id, loadSourceStock, \{ immediate: true \}\)/);
});
