// Runs with Node's built-in test runner: `npm run test:js`.
//
// The stock adjustment ledger (Stock Adjustments, the adjustment page and
// the Stock Movement report) labels each row by its type. Types the server
// writes on its own (purchase order receipts, order fulfilment, transfers,
// work orders) and the ones the API accepts must all have a label, or the
// row reads "order_fulfillment" in every language.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { createI18n } from 'vue-i18n';
import { ADJUSTMENT_TYPES, adjustmentTypeLabel } from '../../resources/js/lib/adjustmentTypes.js';

const base = join(import.meta.dirname, '..', '..');
const read = (path) => readFileSync(join(base, path), 'utf8');
const en = JSON.parse(read('resources/js/i18n/locales/en.json'));
const { t, te } = createI18n({ legacy: false, locale: 'en', messages: { en } }).global;

function phpFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) return phpFiles(path);
        return name.endsWith('.php') ? [path] : [];
    });
}

// The top-level arguments of every call that starts with `opener`.
function callArguments(source, opener) {
    const calls = [];
    let at = source.indexOf(opener);
    while (at !== -1) {
        const args = [];
        let depth = 0;
        let current = '';
        let quote = null;
        for (let i = at + opener.length; i < source.length; i++) {
            const ch = source[i];
            if (quote) {
                current += ch;
                if (ch === quote && source[i - 1] !== '\\') quote = null;
                continue;
            }
            if (ch === "'" || ch === '"') { quote = ch; current += ch; continue; }
            if ('([{'.includes(ch)) depth++;
            if (')]}'.includes(ch)) {
                if (depth === 0) { args.push(current.trim()); break; }
                depth--;
            }
            if (ch === ',' && depth === 0) { args.push(current.trim()); current = ''; continue; }
            current += ch;
        }
        calls.push(args);
        at = source.indexOf(opener, at + opener.length);
    }
    return calls;
}

// The types the server can store.
function serverTypes() {
    const types = new Set();
    // Validation lists of every surface that creates an adjustment.
    for (const file of [
        'app/Http/Requests/StockAdjustment/StoreStockAdjustmentRequest.php',
        'app/Http/Requests/Api/StockAdjustment/StoreStockAdjustmentRequest.php',
        'app/GraphQL/Mutations/CreateStockAdjustmentMutation.php',
        'app/Mcp/Tools/AdjustStockTool.php',
        'app/Http/Controllers/Api/ProductVariantController.php',
    ]) {
        for (const match of read(file).matchAll(/'type' => (?:\[[^\]]*'in:([a-z_,]+)'|'[^']*\bin:([a-z_,]+)')/g)) {
            for (const type of (match[1] || match[2]).split(',')) types.add(type);
        }
    }
    // Types written by the services: the type argument of each
    // StockAdjustment::adjust()/adjustVariant() call (third, or `type:`),
    // and of StockTransferService::adjustLine() (fourth).
    const calls = [
        ['StockAdjustment::adjustVariant(', 2],
        ['StockAdjustment::adjust(', 2],
        ['$this->adjustLine(', 3],
    ];
    for (const file of phpFiles(join(base, 'app'))) {
        const source = readFileSync(file, 'utf8');
        for (const [opener, position] of calls) {
            for (const args of callArguments(source, opener)) {
                const named = args.find((arg) => /^type:/.test(arg));
                const literal = (named ? named.replace(/^type:\s*/, '') : args[position]) || '';
                const match = literal.match(/^'([a-z_]+)'$/);
                if (match) types.add(match[1]);
            }
        }
        for (const match of source.matchAll(/StockAdjustment::create\(\[([^\]]*)\]/g)) {
            const type = match[1].match(/'type' => '([a-z_]+)'/);
            if (type) types.add(type[1]);
        }
    }
    for (const match of read('app/Domains/Stock/Services/InterCompanyTransferService.php').matchAll(/public const (?:OUT|IN) = '([a-z_]+)'/g)) types.add(match[1]);
    types.add(read('app/Domains/Catalog/Services/ProductService.php').match(/OPENING_STOCK_TYPE = '([a-z_]+)'/)[1]);

    return [...types].sort();
}

test('every type the server books has a place in the list', () => {
    const types = serverTypes();
    assert.ok(types.length >= 15, `found ${types.length} server types`);
    assert.deepEqual(types.filter((type) => !ADJUSTMENT_TYPES.includes(type)), []);
});

test('every listed type has an English label', () => {
    assert.deepEqual(ADJUSTMENT_TYPES.filter((type) => !te(`stockAdjustments.types.${type}`)), []);
});

test('labels translate known types and keep unknown ones as stored', () => {
    assert.equal(adjustmentTypeLabel('purchase', t, te), 'Purchase Order Receipt');
    assert.equal(adjustmentTypeLabel('order_fulfillment', t, te), 'Order Fulfillment');
    assert.equal(adjustmentTypeLabel('plugin_type', t, te), 'plugin_type');
    assert.equal(adjustmentTypeLabel(null, t, te), '-');
});

test('the adjustments list can be filtered to every type the server books', () => {
    // The filter used the server's hard-coded list of the 8 original types,
    // so rows such as order_fulfillment or transfer_shipped could be seen
    // but not filtered to.
    const page = readFileSync(join(import.meta.dirname, '..', '..', 'resources', 'js', 'Pages', 'StockAdjustments', 'Index.vue'), 'utf8');
    assert.match(page, /import \{ ADJUSTMENT_TYPES, adjustmentTypeLabel \} from '@\/lib\/adjustmentTypes';/);
    assert.match(page, /<option v-for="value in ADJUSTMENT_TYPES" :key="value" :value="value">\{\{ typeLabel\(value\) \}\}<\/option>/);
});
