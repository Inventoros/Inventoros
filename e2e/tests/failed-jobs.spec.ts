import { test, expect } from '../fixtures';

test('the failed jobs page renders for an installation administrator', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    await page.goto('/settings/failed-jobs');
    await expect(page.getByRole('heading', { name: 'Failed jobs', exact: true })).toBeVisible();
    await expect(page.getByText('No failed jobs', { exact: true })).toBeVisible();
    expect(errors).toEqual([]);
});

test('the failed jobs page fits a phone screen', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto('/settings/failed-jobs');
    await expect(page.getByRole('heading', { name: 'Failed jobs', exact: true })).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow).toBeLessThanOrEqual(1);
});
