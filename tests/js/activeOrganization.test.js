// Runs with Node's built-in test runner: `npm run test:js`.

import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    ORGANIZATION_HEADER,
    activeOrganization,
    applyActiveOrganization,
    canViewOrganizations,
    showOrganizationSwitcher,
    withOrganizationHeader,
} from '../../resources/js/lib/activeOrganization.js';

test('the switcher appears for multiple memberships, creation access or a pending invitation', () => {
    const single = { organizations: [{ id: 1 }], pendingInvitations: { count: 0 } };
    assert.equal(showOrganizationSwitcher(undefined), false);
    assert.equal(showOrganizationSwitcher(single), false);
    assert.equal(showOrganizationSwitcher({ ...single, organizations: [{ id: 1 }, { id: 2 }] }), true);
    assert.equal(showOrganizationSwitcher({ ...single, canCreateOrganizations: true }), true);
    assert.equal(showOrganizationSwitcher({ ...single, pendingInvitations: { count: 1 } }), true);
});

test('an invitation alone does not grant access to the overview', () => {
    assert.equal(canViewOrganizations({ organizations: [{ id: 1 }], pendingInvitations: { count: 2 } }), false);
    assert.equal(canViewOrganizations({ organizations: [{ id: 1 }], canCreateOrganizations: true }), true);
    assert.equal(canViewOrganizations({ organizations: [{ id: 1 }, { id: 2 }] }), true);
});

test('the header carries the organization the page was rendered for', () => {
    applyActiveOrganization({ organization: { id: 7, name: 'Acme' } });

    assert.equal(activeOrganization(), 7);
    assert.deepEqual(withOrganizationHeader({ Accept: 'text/html' }), {
        Accept: 'text/html',
        [ORGANIZATION_HEADER]: '7',
    });
});

test('no organization means no header', () => {
    applyActiveOrganization({ organization: null });

    assert.equal(activeOrganization(), null);
    assert.deepEqual(withOrganizationHeader({ Accept: 'text/html' }), { Accept: 'text/html' });

    applyActiveOrganization(undefined);
    assert.deepEqual(withOrganizationHeader(), {});
});

test('a malformed id is ignored', () => {
    applyActiveOrganization({ organization: { id: '7' } });
    assert.equal(activeOrganization(), null);

    applyActiveOrganization({ organization: { id: 0 } });
    assert.equal(activeOrganization(), null);
});
