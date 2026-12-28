import { test, expect } from '../fixtures/setup-fixtures';

/**
 * E2E smoke tests for the Package Manager backend module.
 *
 * Assertions are kept deliberately loose (regex text matchers, role queries)
 * so they survive small wording changes during the upcoming refactor. The
 * more specific flows are covered in their own spec files.
 */
test.describe('Package Manager module', () => {
    test.beforeEach(async ({ backend }) => {
        await backend.openPackageManager();
    });

    test('Module loads and shows all pages', async ({ backend }) => {
        const pm = backend.contentFrame.locator('typo3-package-manager');
        await expect(pm).toBeVisible();

        await backend.pageMenu.click();
        for (const name of ['Installed Packages', 'Search Registry', 'Composer Info', 'Dependency Tree', 'Repositories']) {
            await expect(backend.pageEntry(name)).toBeVisible();
        }
    });

    test('Installed Packages paints quickly and lists at least one package', async ({ backend }) => {
        // The installed list is now served from `vendor/composer/installed.json`
        // only. The slow `composer outdated` check has moved to a separate
        // background request so the card + first row should be on screen
        // well before the outdated call finishes.
        await expect(
            backend.contentFrame.locator('.card-title', { hasText: /Installed Packages/i })
        ).toBeVisible({ timeout: 3000 });

        const rows = backend.contentFrame.locator(
            '.card:has(.card-title:text-matches("Installed Packages")) tbody tr'
        );
        await expect(rows.first()).toBeVisible({ timeout: 3000 });
    });

    test('Search input enforces minimum length hint', async ({ backend }) => {
        await backend.openPage('Search Registry');

        const searchInput = backend.contentFrame.getByRole('searchbox', { name: 'Search packages' });
        await expect(searchInput).toBeVisible();
        await expect(searchInput).toHaveAttribute('placeholder', /Search packages across all repositories/i);

        const hint = backend.contentFrame.locator('small.text-muted', {
            hasText: /Enter at least 2 characters/i,
        });
        await searchInput.fill('a');
        await expect(hint).toBeVisible();

        await searchInput.fill('te');
        await expect(hint).toBeHidden();
    });

    test('Composer Info renders diagnostics cards', async ({ backend }) => {
        await backend.openPage('Composer Info');

        // Composer Info hits the local composer process — slow on a cold cache.
        await expect(
            backend.contentFrame.locator('.card-title', { hasText: /Composer Binary/i })
        ).toBeVisible({ timeout: 60000 });
        await expect(backend.contentFrame.getByText('PHP Version (web)')).toBeVisible();
        await expect(
            backend.contentFrame.locator('.card-title', { hasText: /Diagnostics/i })
        ).toBeVisible();
    });

    test('Composer Info shows the PHP CLI binary', async ({ backend }) => {
        await backend.openPage('Composer Info');

        const card = backend.contentFrame.locator('.card', { hasText: 'PHP Version (CLI)' });
        await expect(card).toBeVisible({ timeout: 60000 });
        await expect(card.getByText('detected', { exact: true })).toBeVisible();
        await expect(card.locator('dt:has-text("PHP CLI Path") + dd code')).toHaveText(/php/);
    });

    test('Composer Info lists protected packages', async ({ backend }) => {
        await backend.openPage('Composer Info');

        await expect(
            backend.contentFrame.locator('.card-title', { hasText: /Protected Packages/i })
        ).toBeVisible({ timeout: 30000 });
        await expect(
            backend.contentFrame.locator('.badge', { hasText: 'typo3/cms-core' })
        ).toBeVisible({ timeout: 30000 });
    });

    test('A page loads its data again', async ({ backend, page }) => {
        const requests: string[] = [];
        page.on('request', (request) => requests.push(request.url().replace(/^.*package-manager\/([\w-]+).*$/, '$1')));
        await backend.openPage('Repositories');
        const refresh = backend.contentFrame.getByRole('button', { name: 'Refresh' });
        await expect(refresh).toBeEnabled();
        requests.length = 0;

        const listResponse = page.waitForResponse(/ajax\/package-manager\/repositories/);
        await refresh.click();
        await listResponse;
        await expect(refresh).toBeEnabled();
        // Not the other pages, although one of them was opened before.
        expect(requests).not.toContain('installed');
        expect(requests).not.toContain('clear-cache');
    });

    test('Check for updates loads the list again', async ({ backend, page }) => {
        const check = backend.contentFrame.getByRole('button', { name: 'Check for updates' });
        await expect(check).toBeEnabled({ timeout: 60000 });
        const listResponse = page.waitForResponse(/ajax\/package-manager\/installed/);
        await check.click();
        await listResponse;
        await expect(backend.contentFrame.getByRole('button', { name: 'Refresh' })).toHaveCount(0);
    });

    test('The menu names and marks the active page', async ({ backend, page }) => {
        await backend.openPage('Composer Info');
        await expect(backend.contentFrame.getByRole('region', { name: 'Composer Info' })).toBeVisible();
        await expect(backend.contentFrame.getByRole('region', { name: 'Installed Packages' })).toBeHidden();

        await backend.pageMenu.click();
        await expect(backend.contentFrame.locator('.module-docheader .dropdown-menu [aria-current="page"]')).toHaveText('Composer Info');
        await expect(backend.pageEntry('Composer Info').locator('.text-primary')).toBeVisible();
        await expect(backend.contentFrame.locator('.module-docheader .dropdown-menu .text-primary')).toHaveCount(1);
    });

    test('The menu can not be used before the module is ready', async ({ backend, page }) => {
        await page.route(/JavaScript\/package-manager\.js/, (route) => route.abort());
        await page.reload();
        await expect(backend.pageMenu).toBeDisabled({ timeout: 60000 });
        // Not the name of a page, it could be the wrong one.
        await expect(backend.pageMenu).toHaveAccessibleName('Page');
    });

    test('The menu works with outdated labels in the browser cache', async ({ backend, page }) => {
        // Browsers keep them for a year, and their address only changes with the installed packages.
        let isOutdated = false;
        await page.route(/language\/domain\/.*package_manager\.module/, async (route) => {
            const response = await route.fetch();
            const labels = await response.text();
            isOutdated = labels.includes('page.menu');
            await route.fulfill({ response, body: labels.replaceAll('page.menu', 'page.unknown') });
        });
        await page.reload();
        await backend.openPage('Repositories');
        expect(isOutdated).toBe(true);
    });

    test('All pages can be opened in a narrow window', async ({ backend, page }) => {
        await page.setViewportSize({ width: 420, height: 800 });
        await backend.openPage('Repositories');
        await expect(backend.pageMenu).toBeInViewport({ ratio: 0.95 });
        await backend.pageMenu.click();
        await expect(backend.pageEntry('Repositories')).toBeInViewport({ ratio: 0.95 });
    });
});
