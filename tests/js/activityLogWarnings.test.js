// Runs with Node's built-in test runner: `npm run test:js`.
//
// The Activity Log marks lockouts as warnings, so a locked customer portal
// account stands out as much as a locked staff account does.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const page = readFileSync(new URL('../../resources/js/Pages/Admin/ActivityLog/Index.vue', import.meta.url), 'utf8');
const warnings = JSON.parse(/const securityWarnings = (\[[^\]]*\]);/.exec(page)[1].replaceAll("'", '"'));

const enumSource = readFileSync(new URL('../../app/Domains/Organizations/Enums/SecurityEvent.php', import.meta.url), 'utf8');
const events = [...enumSource.matchAll(/case \w+ = '([^']+)';/g)].map((match) => match[1]);

test('every lockout event is shown as a warning', () => {
    const lockouts = events.filter((event) => event.endsWith('.lockout') || event.endsWith('_locked'));

    assert.deepEqual(lockouts, ['auth.lockout', 'auth.password_check_locked', 'portal.lockout']);
    for (const event of lockouts) {
        assert.ok(warnings.includes(event), event);
    }
});

test('clearing a sign-in limit is not a warning', () => {
    for (const event of events.filter((event) => event.endsWith('_unlocked'))) {
        assert.ok(!warnings.includes(event), event);
    }
});

test('every warning is a security event', () => {
    for (const event of warnings) {
        assert.ok(events.includes(event), event);
    }
});
