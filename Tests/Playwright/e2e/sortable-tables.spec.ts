import type { Locator, Page } from '@playwright/test';
import { expectNoScrollbar } from '../fixtures/layout';
import { test, expect, BackendHelper } from '../fixtures/setup-fixtures';

/**
 * Tables are sorted with the menus of their headers.
 */
async function sortBy(table: Locator, column: string, entry: string): Promise<void> {
    const header = table.getByRole('columnheader', { name: column });
    await header.getByRole('button', { name: column, exact: true }).click();
    await header.getByRole('button', { name: entry }).click();
}

const firstCells = (table: Locator): Locator => table.locator('tbody tr td:first-child strong');

/**
 * 20 packages in the order p20, p19 … p01 on two pages, and one of another repository.
 */
async function mockSearch(page: Page, options: { failAll?: () => boolean; isLimited?: boolean } = {}): Promise<string[]> {
    const requests: string[] = [];
    const packages = Array.from({ length: 20 }, (_, index) => ({
        name: `vendor/p${String(20 - index).padStart(2, '0')}`, description: '', source: 'packagist.org', otherSources: [], isInstalled: false, isProtected: false,
    }));
    await page.route(/package-manager\/search/, (route) => {
        const query = new URL(route.request().url()).searchParams;
        const all = query.get('all') === '1';
        const current = Number(query.get('page'));
        requests.push(all ? 'all' : String(current));
        const isFailure = all && (options.failAll?.() ?? false);

        return route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                status: 'ok',
                packages: isFailure ? [] : all ? packages : packages.slice((current - 1) * 15, current * 15),
                localResults: [{ ...packages[0], name: 'vendor/p10b', source: 'local' }],
                sources: [{ label: 'local', count: 1 }, { label: 'Packagist.org', count: 20 }],
                failures: isFailure ? [{ label: 'Packagist.org', httpStatus: 503 }] : [],
                total: 20, page: current, perPage: 15, totalPages: 2, isLimited: options.isLimited ?? false,
            }),
        });
    });

    return requests;
}

async function search(backend: BackendHelper): Promise<Locator> {
    await backend.openPackageManager();
    const frame = backend.contentFrame;
    await backend.openPage('Search Registry');
    await frame.getByRole('searchbox', { name: 'Search packages' }).fill('vendor');
    const panel = frame.locator('typo3-package-manager-search-panel');
    await expect(firstCells(panel).nth(1)).toHaveText('vendor/p20');

    return panel;
}

test('The search is sorted across all pages', async ({ backend, page }) => {
    const requests = await mockSearch(page, { isLimited: true });
    const panel = await search(backend);

    await sortBy(panel, 'Package', 'Sort ascending');
    await expect(firstCells(panel).first()).toHaveText('vendor/p01');
    await expect(firstCells(panel)).toHaveCount(15);
    await expect(panel.getByRole('columnheader', { name: 'Package' })).toHaveAttribute('aria-sort', 'ascending');
    await expect(panel).toContainText('Only the most relevant 300');

    // The order stays on the other page, which needs no request.
    await panel.getByRole('button', { name: 'Next' }).click();
    await expect(firstCells(panel)).toHaveText(['vendor/p15', 'vendor/p16', 'vendor/p17', 'vendor/p18', 'vendor/p19', 'vendor/p20']);

    // "Refresh" keeps the order and the page.
    await panel.getByRole('button', { name: 'Refresh' }).click();
    await expect.poll(() => requests).toEqual(['1', 'all', 'all']);
    await expect(panel.getByRole('button', { name: 'Refresh' })).toBeEnabled();
    await expect(firstCells(panel).first()).toHaveText('vendor/p15');

    await sortBy(panel, 'Source', 'Sort ascending');
    await expect(firstCells(panel).first()).toHaveText('vendor/p10b');
    await expect(panel.getByRole('columnheader', { name: 'Package' })).not.toHaveAttribute('aria-sort');
    expect(requests).toEqual(['1', 'all', 'all']);

    await sortBy(panel, 'Source', 'Sort by relevance');
    await expect(firstCells(panel).nth(1)).toHaveText('vendor/p20');
    await expect(panel).not.toContainText('Only the most relevant 300');
    await expect.poll(() => requests).toEqual(['1', 'all', 'all', '1']);
});

test('The search keeps its order if not all results can be loaded', async ({ backend, page }) => {
    let isBroken = true;
    await mockSearch(page, { failAll: () => isBroken });
    const panel = await search(backend);

    await sortBy(panel, 'Package', 'Sort ascending');
    await expect(panel).toContainText("The results can't be sorted");
    await expect(panel).toContainText('Packagist.org (HTTP status 503)');
    await expect(firstCells(panel).nth(1)).toHaveText('vendor/p20');
    await expect(panel.locator('th[aria-sort]')).toHaveCount(0);

    isBroken = false;
    await panel.getByRole('button', { name: 'Try again' }).click();
    await expect(firstCells(panel).first()).toHaveText('vendor/p01');
    await expect(panel).not.toContainText("The results can't be sorted");
});

test('Installed packages are sorted with the keyboard, the filter keeps the order', async ({ backend, page }) => {
    await page.route(/package-manager\/installed/, (route) => route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({
            status: 'ok',
            packages: [['a/one', '1.10.0'], ['b/two', 'dev-main'], ['c/three', '1.9.0']]
                .map(([name, version]) => ({ name, version, description: '', type: 'typo3-cms-extension', isProtected: false })),
        }),
    }));
    await backend.openPackageManager();
    const list = backend.contentFrame.locator('typo3-package-manager-installed-list');
    // The first column has the checkboxes.
    const names = list.locator('.pm-package strong');
    await expect(names).toHaveText(['a/one', 'b/two', 'c/three']);
    await expect(list.getByRole('columnheader', { name: 'Package' })).toHaveAttribute('aria-sort', 'ascending');

    const version = list.getByRole('columnheader', { name: 'Version' });
    const toggle = version.getByRole('button', { name: 'Version', exact: true });
    await toggle.focus();
    await page.keyboard.press('Enter');
    await page.keyboard.press('Tab');
    await expect(version.getByRole('button', { name: 'Sort ascending' })).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(names).toHaveText(['c/three', 'a/one', 'b/two']);
    await expect(version).toHaveAttribute('aria-sort', 'ascending');
    await expect(toggle).toBeFocused();

    await list.getByRole('searchbox').fill('e');
    await expect(names).toHaveText(['c/three', 'a/one']);
});

test('The menu is below its column and completely visible', async ({ backend }) => {
    await backend.openPackageManager();
    const list = backend.contentFrame.locator('typo3-package-manager-installed-list');
    const toggle = list.getByRole('columnheader', { name: 'Version' }).getByRole('button', { name: 'Version', exact: true });
    await toggle.click();
    const menu = list.locator('#pm-sort-installed-version');
    await expect(menu).toBeInViewport({ ratio: 1 });
    const [button, box] = [(await toggle.boundingBox())!, (await menu.boundingBox())!];
    expect(Math.abs(box.x - button.x)).toBeLessThan(10);
    expect(box.y - (button.y + button.height)).toBeGreaterThanOrEqual(0);
    expect(box.y - (button.y + button.height)).toBeLessThan(20);
});

test('Repositories and credentials are sorted', async ({ backend, page }) => {
    await page.route(/package-manager\/repositories/, (route) => route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({
            status: 'ok',
            repositories: ['zebra', 'apple'].map((name) => ({
                name, label: name, type: 'composer', url: `https://${name}.example.org`, canonical: true, only: [], exclude: [],
            })),
            auth: ['b.example.org', 'a.example.org'].map((host) => ({ host, type: 'bearer' })),
            authTypes: [],
        }),
    }));
    await page.route(/package-manager\/auth\/check/, (route) => route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({ status: 'ok', credentialStatus: route.request().postData()?.includes('b.example.org') ? 'invalid' : 'valid' }),
    }));
    await backend.openPackageManager();
    await backend.openPage('Repositories');
    const repositories = backend.contentFrame.locator('.card', { hasText: 'Configured Repositories' });
    await expect(firstCells(repositories)).toHaveText(['zebra', 'apple']);

    await sortBy(repositories, 'Name', 'Sort ascending');
    await expect(firstCells(repositories)).toHaveText(['apple', 'zebra']);
    await sortBy(repositories, 'Name', 'Order of composer.json');
    await expect(firstCells(repositories)).toHaveText(['zebra', 'apple']);

    const credentials = backend.contentFrame.locator('.card', { has: backend.contentFrame.getByRole('columnheader', { name: 'Host' }) });
    await expect(credentials.locator('tbody tr td:first-child')).toHaveText(['a.example.org', 'b.example.org']);
    await sortBy(credentials, 'Host', 'Sort descending');
    await expect(credentials.locator('tbody tr td:first-child')).toHaveText(['b.example.org', 'a.example.org']);

    // Whatever the sorted column is, the table fits into a narrow window.
    await page.setViewportSize({ width: 420, height: 800 });
    for (const column of ['Type', 'Status', 'Host']) {
        await sortBy(credentials, column, 'Sort ascending');
        await expectNoScrollbar(credentials.locator('.pm-sticky-table'));
    }
});

test('The preview lists removals first and can be sorted', async ({ backend, page }) => {
    await page.route(/package-manager\/remove(\?|$)/, (route) => route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({
            status: 'ok',
            operation: {
                id: 'mocked', kind: 'remove', packages: ['b13/container'], dryRun: true, isDone: true, isOwn: true,
                result: {
                    status: 'ok', success: true, command: 'composer remove', output: '', errorOutput: '', localChanges: {},
                    parsed: {
                        operations: [
                            { action: 'updating', package: 'a/updated', version: '1.10.0', newVersion: '1.11.0' },
                            { action: 'removing', package: 'b13/container', version: '1.9.0' },
                        ],
                        warnings: [], errors: [], summary: '1 update, 1 removal',
                    },
                },
            },
        }),
    }));
    await backend.openPackageManager();
    await backend.contentFrame.getByRole('button', { name: 'Remove b13/container' }).click();

    const table = backend.modal.locator.locator('.pm-operations');
    const names = table.locator('tbody tr td:nth-child(2)');
    await expect(names).toHaveText(['b13/container', 'a/updated']);
    await sortBy(table, 'Version', 'Sort descending');
    await expect(names).toHaveText(['a/updated', 'b13/container']);
    await backend.modal.locator.locator('button[name="cancel"]').click();
});
