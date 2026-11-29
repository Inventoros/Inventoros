import { randomUUID } from 'node:crypto';
import { expect, test, type Page } from '@playwright/test';
import { E2E_CLIENT_ORGANIZATION, E2E_STAFF_USER, E2E_TEST_ORGANIZATION, E2E_TEST_USER } from '../test-credentials';

// The active organization belongs to the server session. Give each test its own login.
test.use({ storageState: { cookies: [], origins: [] } });

async function signIn(page: Page, user: { email: string; password: string } = E2E_TEST_USER) {
    await page.goto('/login', { waitUntil: 'networkidle' });
    await page.locator('#email').fill(user.email);
    await page.locator('#password').fill(user.password);
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page.getByRole('heading', { name: 'Dashboard', exact: true })).toBeVisible();
}

test('switch organizations and compare their inventory figures', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await signIn(page);
    const switcher = page.getByTestId('organization-switcher');
    const search = page.locator('.workspace-search');
    await expect(search).toBeVisible();
    await expect(switcher).toBeVisible();
    const searchBox = (await search.boundingBox())!;
    const switcherBox = (await switcher.boundingBox())!;
    expect(searchBox.x + searchBox.width, 'Search overlaps the organization switcher').toBeLessThanOrEqual(switcherBox.x);
    await switcher.getByRole('button', { name: `Organization: ${E2E_TEST_ORGANIZATION.name}` }).click();
    await expect(switcher.getByRole('option', { name: E2E_TEST_ORGANIZATION.name })).toHaveAttribute('aria-selected', 'true');
    await switcher.getByRole('option', { name: E2E_CLIENT_ORGANIZATION.name }).click();
    await switcher.getByRole('button', { name: `Organization: ${E2E_CLIENT_ORGANIZATION.name}` }).click();
    await expect(switcher.getByRole('option', { name: E2E_CLIENT_ORGANIZATION.name })).toHaveAttribute('aria-selected', 'true');
    await switcher.getByRole('link', { name: 'All organizations' }).click();

    await expect(page.getByRole('heading', { name: 'Organizations', exact: true })).toBeVisible();
    const home = page.getByRole('listitem').filter({ has: page.getByRole('heading', { name: E2E_TEST_ORGANIZATION.name }) });
    const client = page.getByRole('listitem').filter({ has: page.getByRole('heading', { name: E2E_CLIENT_ORGANIZATION.name }) });
    await expect(home.locator('dt').filter({ hasText: 'Active products' }).locator('+ dd')).toHaveText(/^[1-9][\d,]*$/);
    await expect(client.locator('dt').filter({ hasText: 'Active products' }).locator('+ dd')).toHaveText('0');
    await expect(client.locator('dt').filter({ hasText: 'Members' }).locator('+ dd')).toHaveText('2');
    await expect(client.getByText('Active', { exact: true })).toBeVisible();
});

test('create an organization and manage a colleague’s access to its first warehouse', async ({ page }) => {
    test.slow();
    await signIn(page);
    const name = `Northline Logistics ${randomUUID().slice(0, 8)}`;
    const warehouse = 'Northline Distribution';
    const role = 'Dispatch coordinator';
    const dialog = page.getByRole('dialog');
    const colleague = page.getByRole('row').filter({ hasText: E2E_STAFF_USER.email });

    await test.step('create the organization with a warehouse and open Members', async () => {
        await page.goto('/organizations');
        await page.getByRole('link', { name: 'New organization' }).click();
        await page.getByLabel('Organization Name', { exact: true }).fill(name);
        await page.getByLabel('Create a first warehouse').check();
        await page.getByLabel('Warehouse Name').fill(warehouse);
        await page.getByRole('button', { name: 'Create organization' }).click();
        await expect(page).toHaveURL(/\/organization\/members$/);
        await expect(page.getByRole('heading', { name: 'Members', exact: true })).toBeVisible();
        await expect(page.getByTestId('organization-switcher').getByRole('button')).toHaveAccessibleName(`Organization: ${name}`);
        await expect(page.getByRole('row').filter({ hasText: E2E_TEST_USER.email }).getByText('Admin', { exact: true })).toBeVisible();
    });

    await test.step('add the colleague with an organization-specific role and warehouse', async () => {
        // A newly created organization has no custom roles.
        await page.goto('/roles/create');
        await page.getByLabel('Role Name').fill(role);
        await page.locator('input[value="view_products"]').check();
        await page.getByRole('button', { name: 'Create Role' }).click();
        await expect(page).toHaveURL(/\/roles$/);

        await page.goto('/organization/members');
        await page.getByRole('button', { name: 'Add member' }).click();
        await dialog.getByLabel('Search by name or email').fill(E2E_STAFF_USER.email);
        await dialog.getByRole('radio', { name: E2E_STAFF_USER.email }).check();
        await dialog.getByLabel(role, { exact: true }).check();
        await dialog.getByLabel(warehouse, { exact: true }).check();
        await dialog.getByRole('button', { name: 'Add member' }).click();
        await expect(colleague.getByText(`From ${E2E_TEST_ORGANIZATION.name}`, { exact: true })).toBeVisible();
        await expect(colleague.getByText(role, { exact: true })).toBeVisible();
        await expect(colleague.getByText(warehouse, { exact: true })).toBeVisible();
    });

    await test.step('edit access and withdraw the colleague', async () => {
        await colleague.getByRole('button', { name: 'Edit access' }).click();
        await dialog.getByLabel('Base Role').selectOption('manager');
        await dialog.getByLabel(role, { exact: true }).uncheck();
        await dialog.getByRole('button', { name: 'Save Changes' }).click();
        await expect(colleague.getByText('Manager', { exact: true })).toBeVisible();
        await expect(colleague.getByText(role, { exact: true })).toHaveCount(0);
        await expect(colleague.getByText(warehouse, { exact: true })).toBeVisible();

        await colleague.getByRole('button', { name: 'Withdraw' }).click();
        await dialog.getByRole('button', { name: 'Withdraw' }).click();
        await expect(dialog).toBeHidden();
        await expect(colleague).toHaveCount(0);
        await expect(page.getByRole('row').filter({ hasText: E2E_TEST_USER.email })).toBeVisible();
    });
});

test('invite someone by email from the client Members screen', async ({ page }) => {
    await signIn(page);
    await page.goto('/organizations');
    const client = page.getByRole('listitem').filter({ has: page.getByRole('heading', { name: E2E_CLIENT_ORGANIZATION.name }) });
    await client.getByRole('button', { name: 'Members' }).click();
    const member = page.getByRole('row').filter({ hasText: E2E_CLIENT_ORGANIZATION.memberEmail });
    await expect(member.getByText('Home', { exact: true })).toBeVisible();
    await page.getByRole('tab', { name: 'Pending invitations' }).click();
    await expect(page.getByRole('row').filter({ hasText: E2E_CLIENT_ORGANIZATION.invitationEmail })).toBeVisible();

    const email = `dispatch-${randomUUID()}@inventoros.test`;
    await page.getByRole('button', { name: 'Add member' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByRole('tab', { name: 'Invite by email' }).click();
    await dialog.getByLabel('Email', { exact: true }).fill(email);
    await dialog.getByRole('button', { name: 'Send invitation' }).click();
    await expect(dialog).toBeHidden();
    await expect(page.getByRole('tab', { name: 'Pending invitations' })).toHaveAttribute('aria-selected', 'true');
    const invitation = page.getByRole('row').filter({ hasText: email });
    await expect(invitation.getByText('Member', { exact: true })).toBeVisible();

    page.once('dialog', confirmation => confirmation.accept());
    await invitation.getByRole('button', { name: 'Revoke' }).click();
    await expect(invitation).toHaveCount(0);
});

test('warehouse staff cannot see Members in the Admin navigation', async ({ page }) => {
    await signIn(page, E2E_STAFF_USER);
    await page.locator('.workspace-rail').getByRole('button', { name: /^Admin/ }).click();
    const panel = page.locator('#workspace-panel');
    await expect(panel.getByRole('link', { name: 'Settings', exact: true })).toBeVisible();
    await expect(panel.locator('a[href$="/organization/members"]')).toHaveCount(0);
});
