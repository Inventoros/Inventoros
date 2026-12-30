// Runs with Node's built-in test runner: `npm run test:js`.
//
// A security event stores its actor, so the Activity Log only repeats them in
// the details when the account is gone, and labels the console fields.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { ACTION_KEYS, actionMessageKey } from '../../resources/js/lib/activityLabels.js';

const source = readFileSync(new URL('../../resources/js/Pages/Admin/ActivityLog/Index.vue', import.meta.url), 'utf8');
const body = /const securityDetails = (\(activity\) => \{[\s\S]*?\r?\n\});/.exec(source)[1];
const securityDetails = new Function(`return ${body}`)();

const properties = { actor_id: 3, actor_email: 'jo@example.com', actor_name: 'Jo', os_user: 'www', host: 'web-1' };
const fields = (user) => securityDetails({ category: 'security', action: 'backup.restored', user, properties }).map((detail) => detail.field);

test('the actor is not repeated while the account exists', () => {
    assert.deepEqual(fields({ id: 3, name: 'Jo' }), ['os_user', 'host']);
});

test('the actor is shown once the account is gone', () => {
    assert.deepEqual(fields(null), ['actor_email', 'actor_name', 'os_user', 'host']);
});

test('every locale labels the actor and console fields', () => {
    const locales = new URL('../../resources/js/i18n/locales/', import.meta.url);

    for (const file of readdirSync(locales).filter((name) => name.endsWith('.json'))) {
        const labels = JSON.parse(readFileSync(new URL(file, locales), 'utf8')).admin.activityLog.fields;

        for (const field of ['actor_email', 'actor_name', 'os_user', 'host']) {
            assert.ok(labels[field], `${file}: ${field}`);
        }
    }
});

test('every locale labels the unlock events', () => {
    const locales = new URL('../../resources/js/i18n/locales/', import.meta.url);
    const events = ['auth.sign_in_unlocked', 'two_factor.unlocked', 'portal.sign_in_unlocked'];

    for (const event of events) assert.ok(ACTION_KEYS.includes(event), event);

    for (const file of readdirSync(locales).filter((name) => name.endsWith('.json'))) {
        const labels = JSON.parse(readFileSync(new URL(file, locales), 'utf8')).admin.activityLog.actions;

        for (const event of events) assert.ok(labels[actionMessageKey(event)], `${file}: ${event}`);
    }
});
