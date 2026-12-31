// Runs with Node's built-in test runner: `npm run test:js`.
//
// Lower-casing a translated message to splice it into a sentence breaks the
// languages that capitalise nouns ("Diese erstattung", "12 bestellungen") and
// fixes the English word order on every locale. Each sentence gets its own
// message instead, with the count or value as a placeholder.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';

const root = join(import.meta.dirname, '..', '..', 'resources', 'js');

function sourceFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) return name === 'i18n' ? [] : sourceFiles(path);
        return name.endsWith('.vue') || name.endsWith('.js') ? [path] : [];
    });
}

test('no translated message is re-cased in code', () => {
    const offenders = [];
    for (const file of sourceFiles(root)) {
        const lines = readFileSync(file, 'utf8').split('\n');
        lines.forEach((line, index) => {
            if (/\bt\((?:[^()]|\([^()]*\))*\)\.to(?:Locale)?(?:Lower|Upper)Case\(/.test(line)) {
                offenders.push(`${relative(root, file)}:${index + 1}`);
            }
        });
    }
    assert.deepEqual(offenders, []);
});
