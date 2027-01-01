// Runs with Node's built-in test runner: `npm run test:js`.
//
// The bulk price change is refused with validation errors (a value with more
// than four decimals, a new price above the limit, a product that is gone),
// but the modal never showed them: the button just stopped spinning.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { parse } from 'vue/compiler-sfc';

const source = readFileSync(join(import.meta.dirname, '..', '..', 'resources', 'js', 'Pages', 'Products', 'Index.vue'), 'utf8');
const { descriptor } = parse(source);
const script = descriptor.scriptSetup.content;

// The price modal's markup: from its DialogSurface to the closing one.
function priceModal() {
    const template = descriptor.template.content;
    const start = template.indexOf('<DialogSurface :show="!!(showBulkPriceModal)"');
    assert.ok(start > -1, 'the page has the bulk price modal');
    return template.slice(start, template.indexOf('</DialogSurface>', start));
}

// Runs bulkUpdatePrice taken from the page against a fake router.
function loadBulkUpdatePrice(answer) {
    const body = script.match(/const bulkUpdatePrice = \(\) => \{[\s\S]*?\n\};/)?.[0];
    assert.ok(body, 'the page defines bulkUpdatePrice');
    const refs = {
        bulkPriceValue: { value: 2.123456 },
        bulkPriceType: { value: 'percentage' },
        bulkProcessing: { value: false },
        bulkPriceErrors: { value: { value: 'stale' } },
        selectedProducts: { value: [1, 2] },
        showBulkPriceModal: { value: true },
    };
    const router = {
        post: (url, data, options) => {
            if (answer.errors) options.onError?.(answer.errors);
            else options.onSuccess?.({});
            options.onFinish?.();
        },
    };
    const runExclusive = (busy, start) => start(() => { busy.value = false; });
    const route = (name) => name;
    const make = new Function('router', 'route', 'runExclusive', ...Object.keys(refs), `${body}\nreturn bulkUpdatePrice;`);
    return { run: make(router, route, runExclusive, ...Object.values(refs)), refs };
}

test('a refused price change keeps the modal open with the server errors', () => {
    const errors = { value: 'The value field must have 0-4 decimal places.' };
    const { run, refs } = loadBulkUpdatePrice({ errors });
    run();
    assert.deepEqual(refs.bulkPriceErrors.value, errors);
    assert.equal(refs.showBulkPriceModal.value, true);
    assert.deepEqual(refs.selectedProducts.value, [1, 2]);
});

test('an accepted price change clears the errors of an earlier try', () => {
    const { run, refs } = loadBulkUpdatePrice({});
    run();
    assert.deepEqual(refs.bulkPriceErrors.value, {});
    assert.equal(refs.showBulkPriceModal.value, false);
});

test('the modal shows the errors for the value, the type and the products', () => {
    const modal = priceModal();
    for (const field of ['value', 'type', 'ids']) {
        assert.match(modal, new RegExp(`fieldErrors\\(bulkPriceErrors, '${field}'\\)`), field);
    }
    assert.match(modal, /role="alert"/);
});

test('opening the modal again starts without the last errors', () => {
    assert.match(source, /const openBulkPriceModal = \(\) => \{\s*bulkPriceErrors\.value = \{\};\s*showBulkPriceModal\.value = true;/);
    assert.match(descriptor.template.content, /@click="openBulkPriceModal"/);
});
