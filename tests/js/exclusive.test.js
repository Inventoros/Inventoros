// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { runExclusive } from '../../resources/js/lib/exclusive.js';

test('a second click while the request runs sends nothing', () => {
    const busy = { value: false };
    const sent = [];
    let finish;
    const click = () => runExclusive(busy, (done) => { sent.push('post'); finish = done; });

    assert.equal(click(), true);
    assert.equal(click(), false);
    assert.deepEqual(sent, ['post']);
    assert.equal(busy.value, true);

    finish();
    assert.equal(busy.value, false);
    assert.equal(click(), true);
    assert.deepEqual(sent, ['post', 'post']);
});

test('a request that throws while starting frees the button', () => {
    const busy = { value: false };
    assert.throws(() => runExclusive(busy, () => { throw new Error('offline'); }));
    assert.equal(busy.value, false);
});

test('duplicating a product is sent once per click', () => {
    for (const page of ['Index', 'Show']) {
        const source = readFileSync(join(import.meta.dirname, '..', '..', 'resources', 'js', 'Pages', 'Products', `${page}.vue`), 'utf8');
        assert.match(source, /runExclusive\(duplicating, \(done\) => router\.post\(route\('products\.duplicate'/, `${page}.vue`);
        assert.match(source, /@click="duplicateProduct[^"]*"[^>]*:disabled="duplicating"|:disabled="duplicating"[^>]*@click="duplicateProduct/, `${page}.vue disables the button`);
    }
});
