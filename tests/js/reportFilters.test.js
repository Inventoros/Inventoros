// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { reportFilterPayload } from '../../resources/js/lib/reportFilters.js';

test('a number typed into a numeric filter is sent as text', () => {
    // v-model on <input type="number"> yields a JS number.
    assert.deepEqual(reportFilterPayload([{ field: 'price', operator: 'gt', value: 10 }]), [
        { field: 'price', operator: 'gt', value: '10' },
    ]);
    assert.deepEqual(reportFilterPayload([{ field: 'price', operator: 'eq', value: 0 }])[0].value, '0');
});

test('incomplete rows are dropped and empty values stay empty', () => {
    assert.deepEqual(reportFilterPayload([
        { field: '', operator: 'eq', value: 'x' },
        { field: 'sku', operator: '', value: 'x' },
        { field: 'sku', operator: 'is_null', value: null },
        { field: 'name', operator: 'contains', value: 'bolt' },
    ]), [
        { field: 'sku', operator: 'is_null', value: null },
        { field: 'name', operator: 'contains', value: 'bolt' },
    ]);
    assert.deepEqual(reportFilterPayload(null), []);
});

test('both builder pages send filters through the payload helper', () => {
    for (const page of ['Create', 'Edit']) {
        const source = readFileSync(join(import.meta.dirname, '..', '..', 'resources', 'js', 'Pages', 'Reports', 'Builder', `${page}.vue`), 'utf8');
        assert.doesNotMatch(source, /filters\.filter\(/, `${page}.vue cleans filters by hand`);
        assert.equal(source.match(/reportFilterPayload\(/g)?.length, 2, `${page}.vue uses the helper for save and preview`);
    }
});
