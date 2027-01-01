// Runs with Node's built-in test runner: `npm run test:js`.
//
// The scanner dialog has a "Camera" and a "Manual" button. Both used to call
// the same toggle, so pressing "Camera" while the camera was already on
// switched it off and dropped the product just found.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { parse } from 'vue/compiler-sfc';

const source = readFileSync(join(import.meta.dirname, '..', '..', 'resources', 'js', 'Components', 'BarcodeScannerModal.vue'), 'utf8');
const { descriptor } = parse(source);

// Builds setMode from the component source against plain refs.
function loadSetMode() {
    const body = descriptor.scriptSetup.content.match(/const setMode = \(mode\) => \{[\s\S]*?\n\};/)?.[0];
    assert.ok(body, 'the component defines setMode(mode)');
    const refs = Object.fromEntries(['scannerMode', 'scannerEnabled', 'errorMessage', 'foundProduct', 'foundVariant', 'foundLocation'].map((name) => [name, { value: null }]));
    const setMode = new Function(...Object.keys(refs), `${body}\nreturn setMode;`)(...Object.values(refs));
    return { setMode, refs };
}

test('pressing the mode already selected keeps it and what was found', () => {
    const { setMode, refs } = loadSetMode();
    refs.scannerMode.value = 'camera';
    refs.scannerEnabled.value = true;
    refs.foundProduct.value = { id: 1 };
    setMode('camera');
    assert.equal(refs.scannerMode.value, 'camera');
    assert.equal(refs.scannerEnabled.value, true);
    assert.deepEqual(refs.foundProduct.value, { id: 1 });
});

test('pressing the other mode switches to it', () => {
    const { setMode, refs } = loadSetMode();
    refs.scannerMode.value = 'camera';
    refs.scannerEnabled.value = true;
    refs.foundProduct.value = { id: 1 };
    setMode('manual');
    assert.equal(refs.scannerMode.value, 'manual');
    assert.equal(refs.scannerEnabled.value, false);
    assert.equal(refs.foundProduct.value, null);
    setMode('camera');
    assert.equal(refs.scannerEnabled.value, true);
});

test('each mode button selects its own mode and reports whether it is on', () => {
    const template = descriptor.template.content;
    for (const mode of ['camera', 'manual']) {
        assert.match(template, new RegExp(`:aria-pressed="scannerMode === '${mode}'"\\s*@click="setMode\\('${mode}'\\)"`), mode);
    }
});
