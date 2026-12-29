// Runs with Node's built-in test runner: `npm run test:js`.
//
// Settings > API tokens preselects the expiry the server names (90 days),
// keeps "Never" as the last choice, and tells the user when the new token
// expires.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = readFileSync(new URL('../../resources/js/Pages/Settings/ApiTokens/Index.vue', import.meta.url), 'utf8');
const en = JSON.parse(readFileSync(new URL('../../resources/js/i18n/locales/en.json', import.meta.url), 'utf8'));

test('a new token starts with the default expiry the server gives', () => {
    assert.match(source, /defaultExpiryDays: \{ type: Number, default: null \}/);
    assert.match(source, /expires_in_days: props\.defaultExpiryDays,/);
    assert.doesNotMatch(source, /expires_in_days: null,/);
});

test('"Never" stays a choice, after the expiries', () => {
    const select = source.slice(source.indexOf('id="api-token-expiry"'), source.indexOf('</select>'));
    const days = select.indexOf('v-for="days in expiryDays"');
    const never = select.indexOf(':value="null"');

    assert.ok(days > 0, 'the expiries are offered');
    assert.ok(never > days, '"Never" comes after them');
});

test('the one-time reveal says when the new token expires', () => {
    assert.match(source, /page\.props\.flash\?\.newApiTokenExpiresAt/);
    assert.ok(en.settings.apiTokens.newTokenExpires.includes('{date}'));
    assert.equal(typeof en.settings.apiTokens.newTokenNeverExpires, 'string');
});
