// Runs with Node's built-in test runner: `npm run test:js`.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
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

// A flag set before a request and cleared only in onSuccess/onError stays
// set when the request fails any other way (a 403, a 500, a dropped
// connection: Inertia calls neither), leaving the buttons disabled until the
// page is reloaded. onFinish runs after every outcome.
function flagsNotClearedOnFinish(source) {
    const stuck = [];
    for (const match of source.matchAll(/(\w+)\.value = true;\s*\n\s*(?:router|\w*[fF]orm)\.(?:post|put|patch|delete)\(/g)) {
        let depth = 1;
        let call = '';
        for (let i = match.index + match[0].length; i < source.length && depth > 0; i++) {
            if (source[i] === '(') depth++;
            if (source[i] === ')') depth--;
            call += source[i];
        }
        if (!new RegExp(`onFinish:[\\s\\S]*?${match[1]}\\.value = false`).test(call)) {
            stuck.push(`${source.slice(0, match.index).split('\n').length} ${match[1]}`);
        }
    }
    return stuck;
}

test('the busy-flag check tells onFinish from onSuccess/onError', () => {
    assert.deepEqual(flagsNotClearedOnFinish(`busy.value = true;
    router.post(url, {}, { onSuccess: () => { busy.value = false; }, onError: () => { busy.value = false; } });`), ['1 busy']);
    assert.deepEqual(flagsNotClearedOnFinish(`busy.value = true;
    router.post(url, {}, { onFinish: () => { busy.value = false; } });`), []);
});

test('busy flags are cleared however a request ends', () => {
    const root = join(import.meta.dirname, '..', '..', 'resources', 'js');
    const files = (dir) => readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) return files(path);
        return /\.(vue|js)$/.test(name) ? [path] : [];
    });
    const offenders = files(root).flatMap((file) => flagsNotClearedOnFinish(readFileSync(file, 'utf8'))
        .map((where) => `${relative(root, file).split('\\').join('/')}:${where}`));
    assert.deepEqual(offenders, []);
});

test('the product bulk actions free their buttons when the request ends', () => {
    const source = readFileSync(join(import.meta.dirname, '..', '..', 'resources', 'js', 'Pages', 'Products', 'Index.vue'), 'utf8');
    for (const action of ['delete', 'update-category', 'update-price']) {
        assert.match(source, new RegExp(`runExclusive\\(bulkProcessing, \\(done\\) => router\\.post\\(route\\('products\\.bulk\\.${action}'\\)(?:(?!\\}\\)\\);)[\\s\\S])*onFinish: done`), action);
    }
});
