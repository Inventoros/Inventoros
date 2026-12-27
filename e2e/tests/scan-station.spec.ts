import { expect, test, type Page } from '@playwright/test';
import { execSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';

/**
 * Drives the scan station with the keyboard only, the way a keyboard-wedge
 * scanner does: type the code, press Enter. No test here clicks.
 *
 * Each test seeds an organization of its own (E2EScanStationSeeder), so the
 * stock it moves and the documents it completes never touch another spec.
 */

type Codes = {
    email: string;
    password: string;
    po: string;
    order: string;
    audit: string;
    bolt: string;
    nut: string;
    washer: string;
    binA: string;
    binB: string;
    binC: string;
};

test.use({ storageState: { cookies: [], origins: [] } });

// One test at a time: a test's seeding must not hold the SQLite write lock
// while another test's scans are being written (a local SQLite database
// refuses the second writer instead of waiting).
test.describe.configure({ mode: 'default' });

function seed(): Codes {
    let output: string;
    try {
        // Through the shell, so a php.bat shim (Windows) runs too.
        output = execSync('php artisan db:seed --class=E2EScanStationSeeder --force', {
            env: { ...process.env, E2E_SCAN_STATION_ID: randomUUID() },
            encoding: 'utf8',
            stdio: 'pipe',
        });
    } catch (error) {
        const failure = error as Error & { stdout?: string; stderr?: string };
        throw new Error(`Scan station fixture failed: ${failure.message} ${failure.stdout || ''} ${failure.stderr || ''}`);
    }
    const line = output.match(/SCAN_STATION=(\{.*\})/)?.[1];
    expect(line).toBeTruthy();
    return JSON.parse(line!);
}

async function openStation(page: Page): Promise<Codes> {
    const codes = seed();
    await page.goto('/login', { waitUntil: 'networkidle' });
    await page.locator('#email').fill(codes.email);
    await page.locator('#password').fill(codes.password);
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/dashboard$/);
    await page.goto('/scan', { waitUntil: 'networkidle' });
    await expect(page.getByTestId('scan-input')).toBeFocused();
    return codes;
}

async function scan(page: Page, code: string) {
    await page.keyboard.type(code, { delay: 5 });
    await page.keyboard.press('Enter');
}

const status = (page: Page) => page.getByTestId('status');

test('receives a purchase order by scan, keyboard only', async ({ page }) => {
    const codes = await openStation(page);

    await scan(page, 'CMD:MODE:RECEIVE');
    await expect(page.getByTestId('prompt')).toContainText('purchase order');

    await scan(page, codes.po);
    await expect(status(page)).toContainText(codes.po);

    await scan(page, codes.bolt);
    await expect(status(page)).toContainText('Received 1 x SCN-BOLT-10');

    await scan(page, 'x4');
    await expect(status(page)).toContainText('Quantity 4');
    await scan(page, codes.bolt);
    await expect(status(page)).toContainText('Received 4 x SCN-BOLT-10');

    // Focus never leaves the scan field.
    await expect(page.getByTestId('scan-input')).toBeFocused();
    await expect(page.getByTestId('po-lines')).toContainText('15');
});

test('moves stock between bins and undoes it, keyboard only', async ({ page }) => {
    const codes = await openStation(page);

    await scan(page, 'CMD:MODE:MOVE');
    await scan(page, codes.binA);
    await expect(status(page)).toContainText('S-A-01');
    await scan(page, codes.nut);
    await expect(status(page)).toContainText('SCN-NUT-10');
    await scan(page, 'x5');
    await scan(page, codes.binC);
    await expect(status(page)).toContainText('Moved 5 x SCN-NUT-10 from S-A-01 to S-B-01');

    await page.keyboard.press('F8');
    await expect(status(page)).toContainText('undone');
    await expect(page.getByTestId('history')).toContainText('undone');
});

test('adjusts with a reason from command barcodes, keyboard only', async ({ page }) => {
    const codes = await openStation(page);

    await scan(page, 'CMD:MODE:ADJUST');
    await scan(page, codes.binB);
    await expect(status(page)).toContainText('S-A-02');
    await scan(page, codes.washer);
    await expect(status(page)).toContainText('SCN-WSH-10');
    await scan(page, '-2');
    await scan(page, 'CMD:REASON:DAMAGE');
    await expect(page.getByTestId('pending')).toContainText('Damage');
    await page.keyboard.press('Enter');
    await expect(status(page)).toContainText('Adjusted SCN-WSH-10 by -2');
});

test('Done in Adjust leaves no broken session behind', async ({ page }) => {
    const codes = await openStation(page);

    await scan(page, 'CMD:MODE:ADJUST');
    await scan(page, codes.binB);
    await scan(page, codes.washer);
    await scan(page, '-1');
    await scan(page, 'CMD:REASON:DAMAGE');
    await page.keyboard.press('Enter');
    await expect(status(page)).toContainText('Adjusted SCN-WSH-10 by -1');

    await page.keyboard.press('F9');
    await expect(page.getByTestId('mode')).toHaveCount(0);

    // A full second adjustment must go through (it used to fail on Enter).
    await scan(page, 'CMD:MODE:ADJUST');
    await scan(page, codes.binB);
    await scan(page, codes.washer);
    await scan(page, '-1');
    await scan(page, 'CMD:REASON:DAMAGE');
    await page.keyboard.press('Enter');
    await expect(status(page)).toContainText('Adjusted SCN-WSH-10 by -1');
});

test('picks an order and hands it to a shipment, keyboard only', async ({ page }) => {
    const codes = await openStation(page);

    await scan(page, 'CMD:MODE:PICK');
    await scan(page, codes.order);
    await expect(page.getByTestId('lines')).toBeVisible();

    await scan(page, codes.binA);
    await expect(status(page)).toContainText('S-A-01');
    await scan(page, 'x4');
    await scan(page, codes.bolt);
    await expect(status(page)).toContainText('Picked 4 x SCN-BOLT-10');
    await scan(page, 'x4');
    await scan(page, codes.nut);
    await expect(status(page)).toContainText('Picked 4 x SCN-NUT-10');

    // A scan that would over-pick is refused, loudly, and changes nothing.
    await scan(page, codes.nut);
    await expect(status(page)).toContainText('Only 0 left to pick');
    await expect(status(page)).toHaveAttribute('data-kind', 'error');

    await page.keyboard.press('F9');
    await expect(page.getByTestId('finished')).toContainText('Shipment created with 8 units');
});

test('Esc keeps a pick with picked units; Abandon needs two scans and any other input disarms it', async ({ page }) => {
    const codes = await openStation(page);

    await scan(page, 'CMD:MODE:PICK');
    await scan(page, codes.order);
    await scan(page, codes.binA);
    await scan(page, 'x4');
    await scan(page, codes.bolt);
    await expect(status(page)).toContainText('Picked 4 x SCN-BOLT-10');

    // The first Esc drops the pending bin; the rest find nothing to cancel.
    // Before, the second Esc cancelled the whole session.
    await page.keyboard.press('Escape');
    await expect(status(page)).toContainText('Cancelled');
    await page.keyboard.press('Escape');
    await expect(status(page)).toContainText('Nothing to cancel. To discard this session, use Abandon.');
    await expect(status(page)).toHaveAttribute('data-kind', 'info');
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('lines')).toContainText('SCN-BOLT-10');
    await expect(page.getByTestId('lines')).toContainText('4');

    // Arm, then Esc keeps it.
    await scan(page, 'CMD:ABANDON');
    await expect(status(page)).toContainText('Scan Abandon again to discard this session and its 4 scanned units');
    await expect(status(page)).toHaveAttribute('data-kind', 'held');
    await page.keyboard.press('Escape');
    await expect(status(page)).toContainText('Kept.');
    await expect(page.getByTestId('lines')).toContainText('SCN-BOLT-10');

    // Arm, scan something else, Abandon again: armed again, not discarded.
    await scan(page, 'CMD:ABANDON');
    await scan(page, codes.binA);
    await scan(page, 'CMD:ABANDON');
    await expect(status(page)).toContainText('Scan Abandon again');
    await expect(page.getByTestId('lines')).toBeVisible();

    // The second Abandon in a row discards the session. The station drops a
    // repeat of the same barcode within 300 ms as scanner bounce, so confirm
    // with the button (never debounced), as an operator reading the prompt would.
    await page.getByTestId('abandon').click();
    await expect(status(page)).toContainText('Session cancelled');
    await expect(page.getByTestId('lines')).toHaveCount(0);
});

test('counts into a stock audit and refuses an unknown code, keyboard only', async ({ page }) => {
    const codes = await openStation(page);

    await scan(page, 'CMD:MODE:COUNT');
    await scan(page, codes.audit);
    await expect(status(page)).toContainText(codes.audit);
    await scan(page, 'x10');
    await scan(page, codes.washer);
    await expect(status(page)).toContainText('counted: 10');
    await scan(page, codes.washer);
    await expect(status(page)).toContainText('counted: 11');

    await scan(page, 'NOT-A-REAL-CODE');
    await expect(status(page)).toContainText('Nothing matches');

    // Esc never discards the session, however often it is pressed.
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await expect(status(page)).toContainText('Nothing to cancel');
    await expect(page.getByTestId('lines')).toBeVisible();

    await scan(page, 'CMD:ABANDON');
    await expect(status(page)).toContainText('Scan Abandon again');
    // A deliberate second scan, after the prompt: a repeat within 300 ms is
    // dropped as scanner bounce.
    await page.waitForTimeout(350);
    await scan(page, 'CMD:ABANDON');
    await expect(status(page)).toContainText('Session cancelled');
    await expect(page.getByTestId('lines')).toHaveCount(0);

    await page.keyboard.press('Escape');
    await expect(page.getByTestId('menu')).toBeVisible();
});

test('works on a 375px handheld, and links to the command sheet and history', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 740 });
    await openStation(page);

    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow).toBeLessThanOrEqual(0);

    await scan(page, '1');
    await expect(page.getByTestId('mode')).toBeVisible();
    await expect(page.getByTestId('scan-input')).toBeFocused();

    await page.goto('/scan/commands', { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { level: 1, name: 'Command barcodes' })).toBeVisible();
    await expect(page.getByTestId('command-card').first()).toContainText('CMD:CONFIRM');

    await page.goto('/scan/history', { waitUntil: 'networkidle' });
    await expect(page.getByRole('heading', { level: 1, name: 'Scan history' })).toBeVisible();
});
