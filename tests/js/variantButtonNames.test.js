// Runs with Node's built-in test runner: `npm run test:js`.
//
// Each option (Size, Colour) and each of its values (S, M, L) has a small
// remove button. They were all named "Delete", so a screen reader user heard
// five identical buttons and could not tell which value each one removes.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

const base = join(import.meta.dirname, '..', '..', 'resources', 'js');
const component = readFileSync(join(base, 'Components', 'ProductVariantManager.vue'), 'utf8');
const en = JSON.parse(readFileSync(join(base, 'i18n', 'locales', 'en.json'), 'utf8'));

const buttonFor = (handler) => component.match(new RegExp(`<button[^>]*?@click="${handler}\\(`))?.[0];

test('the option remove button names the option', () => {
    const button = buttonFor('removeOption');
    assert.ok(button, 'the component has the option remove button');
    assert.match(button, /:aria-label="t\('components\.variantManager\.removeOption', \{ option: option\.name \}\)"/);
    assert.match(en.components.variantManager.removeOption, /\{option\}/);
});

test('each value remove button names the value and its option', () => {
    const button = buttonFor('removeValueFromOption');
    assert.ok(button, 'the component has the value remove button');
    assert.match(button, /:aria-label="t\('components\.variantManager\.removeValue', \{ value, option: option\.name \}\)"/);
    assert.match(en.components.variantManager.removeValue, /\{value\}[\s\S]*\{option\}/);
});
