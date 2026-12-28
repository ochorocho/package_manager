import type { Locator } from '@playwright/test';
import { expectNoScrollbar } from '../fixtures/layout';
import { test, expect } from '../fixtures/setup-fixtures';

/**
 * Long lists with long names, so each table is higher than the page.
 */
const NAMES = Array.from({ length: 40 }, (_, i) => `vendor-with-a-long-name/package-with-a-long-name-${i}`);

const ANSWERS: Record<string, object> = {
    installed: { packages: NAMES.map((name) => ({ name, version: 'v14.3.14', description: 'A description', isProtected: false })) },
    outdated: { outdated: {} },
    audit: { advisories: [], abandoned: {} },
    search: {
        packages: NAMES.map((name) => ({ name, description: 'A description', source: 'packagist.org', otherSources: [] })),
        localResults: [], sources: [], failures: [], total: NAMES.length, page: 1, totalPages: 1,
    },
    repositories: {
        repositories: NAMES.map((name) => ({ name, label: name, type: 'vcs', url: `https://git.example.com/${name}.git` })),
        auth: NAMES.map((name) => ({ host: `${name.replace('/', '.')}.example.com`, type: 'bearer' })),
        authTypes: [],
    },
    'auth/check': { credentialStatus: 'valid' },
};

async function expectStickyHeader(table: Locator, column: string): Promise<void> {
    await expect(table).toBeVisible({ timeout: 60000 });
    await expectNoScrollbar(table);
    const lastRow = table.getByRole('row').last();
    await lastRow.evaluate((row) => row.scrollIntoView({ behavior: 'instant', block: 'end' }));
    const header = table.getByRole('columnheader', { name: column, exact: true });
    await expect(header).toBeInViewport({ ratio: 0.95 });

    // A control above the visible rows is scrolled into view, but not behind the header.
    const control = table.getByRole('row').nth(5).locator('a, button:enabled, input:enabled').first();
    if (await control.count() > 0) {
        await control.blur();
        await control.focus();
        await expect(async () => {
            const [controlBox, headerBox] = [(await control.boundingBox())!, (await header.boundingBox())!];
            expect(controlBox.y).toBeGreaterThanOrEqual(headerBox.y + headerBox.height - 1);
        }).toPass({ timeout: 10000 });
    }
}

const TABLES = [
    { title: 'Installed packages', pageName: 'Installed Packages', element: 'installed-list', index: 0, column: 'Package' },
    { title: 'Search results', pageName: 'Search Registry', element: 'search-panel', index: 0, column: 'Package' },
    { title: 'Repositories', pageName: 'Repositories', element: 'repositories', index: 0, column: 'Name' },
    { title: 'Credentials', pageName: 'Repositories', element: 'repositories', index: 1, column: 'Host' },
];

for (const { title, pageName, element, index, column } of TABLES) {
    test(`${title}: the header stays visible`, async ({ backend, page }) => {
        for (const [path, answer] of Object.entries(ANSWERS)) {
            await page.route(new RegExp(`ajax/package-manager/${path}\\?`), (route) => route.fulfill({ json: { status: 'ok', ...answer } }));
        }
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await backend.openPage(pageName);
        if (element === 'search-panel') {
            await frame.getByRole('searchbox', { name: 'Search packages' }).fill('vendor');
        }
        const table = frame.locator(`typo3-package-manager-${element} .pm-sticky-table`).nth(index);
        await expectStickyHeader(table, column);

        await page.setViewportSize({ width: 420, height: 800 });
        await expectStickyHeader(table, column);
        // The page is not wider than the window.
        expect(await frame.locator('html').evaluate((html) => html.scrollWidth - html.clientWidth)).toBeLessThanOrEqual(0);
    });
}

test('The header of the changes stays visible in the dialog', async ({ backend, page }) => {
    await page.route(/ajax\/package-manager\/update\?/, (route) => route.fulfill({ json: {
        status: 'ok',
        operation: {
            id: 'mocked', kind: 'update', packages: [], dryRun: true, isDone: true, isOwn: true,
            result: {
                status: 'ok', success: true, command: 'composer update', output: '', errorOutput: '', localChanges: {},
                parsed: {
                    operations: NAMES.map((name) => ({ action: 'updating', package: name, version: '1.0.0', newVersion: '1.1.0' })),
                    warnings: [], errors: [], summary: '40 to update',
                },
            },
        },
    } }));
    await backend.openPackageManager();
    await backend.contentFrame.getByRole('button', { name: 'Update all' }).click({ timeout: 60000 });

    await expectStickyHeader(backend.modal.locator.locator('.pm-sticky-table'), 'Package');
});
