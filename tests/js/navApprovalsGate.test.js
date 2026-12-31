// Runs with Node's built-in test runner: `npm run test:js`.
//
// The Approvals sidebar item must be shown to everyone who can decide a
// request of any kind, the same set the server counts for its badge
// (HandleInertiaRequests::pendingApprovalsCount). Otherwise an approver of
// one kind (sales orders) gets a badge count but no link to the queue.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

const base = join(import.meta.dirname, '..', '..');
const read = (path) => readFileSync(join(base, path), 'utf8');

const quoted = (text) => [...text.matchAll(/'([a-z_]+)'/g)].map((m) => m[1]).sort();

test('the Approvals nav item is gated on every approve permission', () => {
    const layout = read('resources/js/Layouts/AppLayout.vue');
    const item = layout.split('\n').find((line) => line.includes("route('approvals.index')"));
    assert.ok(item, 'AppLayout.vue has an Approvals item');
    const gate = quoted(item.match(/perm:\s*(\[[^\]]*\])/)[1]);

    const enumValues = [...read('app/Domains/Organizations/Enums/Permission.php').matchAll(/case APPROVE_\w+ = '([a-z_]+)'/g)]
        .map((m) => m[1])
        .sort();
    assert.ok(enumValues.length >= 4);
    assert.deepEqual(gate, enumValues);

    const middleware = read('app/Http/Middleware/HandleInertiaRequests.php');
    const counted = quoted(middleware.match(/'pendingApprovalsCount'[\s\S]*?hasAnyPermission\(\[([\s\S]*?)\]/)[1]);
    assert.deepEqual(gate, counted);
});
