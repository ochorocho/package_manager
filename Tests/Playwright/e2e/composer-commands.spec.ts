import { expectNoScrollbar } from '../fixtures/layout';
import { test, expect } from '../fixtures/setup-fixtures';

/**
 * Audit, updates of several packages, versions and dependencies. Nothing is
 * changed: operations stop at the dry run.
 */
test.describe('Package Manager Composer commands', () => {
    test('Security problems are listed and can be updated', async ({ backend, page }) => {
        await page.route(/package-manager\/audit/, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                status: 'ok',
                advisories: [{
                    package: 'vendor/insecure', title: 'Cross-site scripting', cve: 'CVE-2026-0001',
                    severity: 'high', affectedVersions: '<2.0', link: 'https://example.com/advisory',
                }],
                abandoned: { 'vendor/old': 'vendor/new' },
            }),
        }));
        await backend.openPackageManager();
        const audit = backend.contentFrame.locator('typo3-package-manager-security-audit');

        await expect(audit).toContainText('1 known security problem');
        await expect(audit).toContainText('high · CVE-2026-0001 · Cross-site scripting');
        await expect(audit).toContainText('vendor/old (use vendor/new instead)');
        await expect(audit.getByRole('button', { name: 'Update vendor/insecure' })).toBeEnabled();
    });

    test('The real audit has a result', async ({ backend }) => {
        await backend.openPackageManager();
        const audit = backend.contentFrame.locator('typo3-package-manager-security-audit');

        await expect(audit).toContainText(/No known security problems|known security problem/, { timeout: 60000 });
    });

    test('All packages can be updated to patch versions only', async ({ backend }) => {
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await frame.getByRole('button', { name: 'Options' }).click();
        await frame.getByLabel('Only patch versions').check();
        await expect(frame.getByRole('button', { name: 'Options (1 active)' })).toBeVisible();
        await frame.getByRole('button', { name: 'Update all' }).click();

        const modal = backend.modal.locator;
        await expect(modal.locator('code')).toContainText('composer update --patch-only --no-interaction', { timeout: 80000 });
        await expect(modal.getByRole('alert')).toHaveCount(0);
        await modal.locator('button[name="cancel"]').click();
        await expect(frame.getByRole('button', { name: 'Update all' })).toBeEnabled();
    });

    test('Selected packages are updated together', async ({ backend, page }) => {
        await page.route(/package-manager\/outdated/, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                status: 'ok',
                outdated: {
                    'typo3/cms-core': { current: 'v14.0.0', latest: 'v14.0.1', latestStatus: 'semver-safe-update', installable: 'v14.0.1' },
                    'typo3/cms-backend': { current: 'v14.0.0', latest: 'v14.0.1', latestStatus: 'semver-safe-update', installable: 'v14.0.1' },
                },
            }),
        }));
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await expect(frame.locator('button[name="update-selected"]')).toHaveCount(0);
        await frame.getByLabel('Select typo3/cms-core for the update').check();
        await frame.getByLabel('Select typo3/cms-backend for the update').check();
        await frame.getByRole('button', { name: 'Update selected (2)' }).click();

        const command = backend.modal.locator.locator('code');
        await expect(command).toContainText('typo3/cms-core', { timeout: 80000 });
        await expect(command).toContainText('typo3/cms-backend');
    });

    test('A version that an update does not install is only named', async ({ backend, page }) => {
        await page.route(/package-manager\/outdated/, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                status: 'ok',
                outdated: { 'b13/container': { current: '3.2.4', latest: '4.1.4', latestStatus: 'update-possible', installable: null } },
            }),
        }));
        await backend.openPackageManager();
        const row = backend.contentFrame.locator('typo3-package-manager-installed-list tbody tr', { hasText: 'b13/container' });
        await expect(row).toContainText('4.1.4');
        await expect(row.getByTitle(/an update does not install it/)).toBeVisible();
        await expect(row.getByRole('button', { name: 'Update b13/container' })).toHaveCount(0);
        await expect(row.getByRole('checkbox')).toHaveCount(0);
    });

    test('Package details explain dependencies and preview another version', async ({ backend }) => {
        await backend.openPackageManager();
        await backend.contentFrame.getByRole('button', { name: 'Show details of b13/container' }).click();
        const modal = backend.modal.locator;
        await expect(modal.getByText(/Your project/).first()).toBeVisible({ timeout: 60000 });

        // Neither versions for older nor for newer TYPO3 versions are offered.
        const versions = modal.getByRole('row').getByText(/^\d+\.\d+\.\d+$/);
        await expect(versions.filter({ hasText: '4.1.4' })).toHaveCount(1);
        await expect(versions.filter({ hasText: /^[12]\./ })).toHaveCount(0);
        await expect(modal.locator('#pm-versions option[value^="2."]')).toHaveCount(0);

        // The list expands in place, the dialog scrolls and the header stays visible.
        const table = modal.locator('#pm-available-versions');
        await expect(table.locator('tbody tr')).toHaveCount(5);
        const more = modal.getByRole('button', { name: 'Show more' });
        await expect(more.locator('svg')).toBeVisible();
        await more.click();
        const less = modal.getByRole('button', { name: 'Show less' });
        await expect(less).toHaveAttribute('aria-expanded', 'true');
        expect(await table.locator('tbody tr').count()).toBeGreaterThan(5);
        await expectNoScrollbar(modal.locator('.pm-sticky-table'));
        await table.locator('tbody tr').last().scrollIntoViewIfNeeded();
        // Not 1: the position of the sticky header is rounded to parts of a pixel.
        await expect(table.getByRole('columnheader', { name: 'Released' })).toBeInViewport({ ratio: 0.99 });
        await less.click();
        await expect(table.locator('tbody tr')).toHaveCount(5);

        // The newest version is the first one, sorted by the date the oldest.
        const version = table.getByRole('columnheader', { name: 'Version' });
        const released = table.getByRole('columnheader', { name: 'Released' });
        await expect(version).toHaveAttribute('aria-sort', 'descending');
        const newest = await table.locator('tbody code').first().innerText();
        await released.getByRole('button', { name: 'Released', exact: true }).click();
        await released.getByRole('button', { name: 'Sort ascending' }).click();
        await expect(released).toHaveAttribute('aria-sort', 'ascending');
        await expect(released.locator('.dropdown-toggle svg').first()).toBeVisible();
        await expect(table.locator('tbody code').first()).not.toHaveText(newest);

        await modal.getByRole('button', { name: 'Check', exact: true }).click();
        await expect(modal.locator('#pm-version-error')).toBeVisible();

        await modal.getByLabel('Version', { exact: true }).fill('4.1.4');
        await modal.getByRole('button', { name: 'Check', exact: true }).click();
        await expect(modal.getByText('These requirements prevent this version:')).toBeVisible({ timeout: 60000 });

        await modal.getByRole('button', { name: 'Preview installation' }).click();
        // The details may still be closing, they have "code" elements as well.
        await expect(modal.locator('code', { hasText: 'composer require b13/container:4.1.4' })).toBeVisible({ timeout: 80000 });
        await expect(modal.locator('tbody tr', { hasText: 'b13/container' })).toContainText('4.1.4');
        await modal.locator('button[name="cancel"]').click();
        await expect(modal).toBeHidden();
    });

    test('Removal names the packages that still need it', async ({ backend, page }) => {
        await page.route(/package-manager\/dependents/, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                status: 'ok',
                dependents: [
                    { package: 'root', version: 'dev-main', relation: 'requires', target: 'b13/container', constraint: '^3', isProject: true },
                    { package: 'vendor/theme', version: '1.0', relation: 'requires', target: 'b13/container', constraint: '^3', isProject: false },
                ],
            }),
        }));
        await backend.openPackageManager();
        await backend.contentFrame.getByRole('button', { name: 'Remove b13/container' }).click();

        const warning = backend.modal.locator.locator('.callout-warning');
        await expect(warning).toContainText('vendor/theme 1.0', { timeout: 80000 });
        await expect(warning).not.toContainText('Your project');
    });
});
