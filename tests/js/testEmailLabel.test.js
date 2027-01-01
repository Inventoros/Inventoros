// Runs with Node's built-in test runner: `npm run test:js`.
//
// The address field under "Test Email Configuration" was labelled with that
// heading, so a screen reader announced the section, not what to type.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

const base = join(import.meta.dirname, '..', '..', 'resources', 'js');
const page = readFileSync(join(base, 'Pages', 'Settings', 'Partials', 'EmailConfiguration.vue'), 'utf8');
const en = JSON.parse(readFileSync(join(base, 'i18n', 'locales', 'en.json'), 'utf8'));

test('the test email address field says it takes the address to send to', () => {
    const field = page.match(/<input\s+v-model="testEmailAddress"[\s\S]*?\/>/)?.[0];
    assert.ok(field, 'the page has the test email address field');
    const key = field.match(/:aria-label="t\('([\w.]+)'\)"/)?.[1];
    assert.equal(key, 'settings.email.testEmailAddress');
    assert.notEqual(en.settings.email.testEmailAddress, en.settings.email.testEmail);
});
