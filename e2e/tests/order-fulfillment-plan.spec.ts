import { test, expect } from '@playwright/test';

test('comparing warehouses keeps the draft order and clears the plan when a quantity changes', async ({ page }) => {
    await page.goto('/orders/create', { waitUntil: 'networkidle' });
    await page.locator('#customer_name').fill('Planning draft');

    const picker = page.locator('#add_product');
    await picker.focus();
    await picker.fill('SKU-10001');
    await expect(page.locator('.product-picker-popup').getByRole('option')).toHaveCount(1);
    await picker.press('ArrowDown');
    await picker.press('Enter');
    await expect(picker).toHaveValue(/SKU-10001/);
    await page.getByRole('button', { name: 'Add', exact: true }).click();

    const response = page.waitForResponse(response => new URL(response.url()).pathname === '/orders/fulfillment-plan');
    await page.getByRole('button', { name: 'Compare warehouses', exact: true }).click();
    expect((await response).status()).toBe(200);
    await expect(page.getByRole('heading', { name: 'Fulfillment plan', exact: true })).toBeVisible();
    await expect(page.locator('#customer_name')).toHaveValue('Planning draft');
    await expect(page.locator('[aria-live="polite"] section').first()).toBeVisible();

    await page.locator('[id$="-repeat-1-0"]').fill('2');
    await expect(page.locator('[aria-live="polite"] section')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Use warehouse', exact: true })).toHaveCount(0);
    await expect(page).toHaveURL(/orders\/create$/);
});
