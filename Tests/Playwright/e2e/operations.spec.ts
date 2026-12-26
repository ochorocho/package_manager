import { test, expect, BackendHelper } from '../fixtures/setup-fixtures';

/**
 * Operations with a mocked Composer, so nothing is installed. The responses
 * have the format of PackageManagerAjaxController.
 */
const PACKAGE = 'vendor/example';

const response = (changes: Record<string, unknown> = {}) => ({
    status: 'ok',
    success: true,
    dryRun: true,
    command: `composer require ${PACKAGE} --dry-run`,
    output: '',
    errorOutput: '',
    parsed: {
        operations: [{ action: 'installing', package: PACKAGE, version: '1.0.0' }],
        warnings: [],
        errors: [],
        summary: 'Packages: 1 to install.',
    },
    extensionSetupSuccess: true,
    cacheFlushSuccess: true,
    ...changes,
});

const isDryRun = (body: string | null) => /name="dryRun"\s+true|dryRun=true|"dryRun":true/.test(body ?? '');

async function openSearch(backend: BackendHelper, suggestions: Record<string, string> = {}) {
    await backend.page.route('**/package-manager/search*', (route) => route.fulfill({
        json: {
            status: 'ok',
            packages: [{ name: PACKAGE, description: 'Example', isInstalled: false, isProtected: false }],
            localResults: [],
            sources: [],
            total: 1,
            page: 1,
            perPage: 15,
            totalPages: 1,
        },
    }));
    await backend.page.route('**/package-manager/suggestions*', (route) => route.fulfill({
        json: { status: 'ok', suggestions },
    }));
    await backend.openPackageManager();
    await backend.contentFrame.getByRole('tab', { name: /Search Registry/i }).click();
    await backend.contentFrame.locator('input[type="search"]').fill('example');
    const install = backend.contentFrame.getByRole('button', { name: /Install/ }).last();
    await expect(install).toBeEnabled();
    return install;
}

test.describe('Package operations', () => {
    test('The preview lists the changes of the real Composer', async ({ backend }) => {
        await backend.page.route('**/package-manager/search*', (route) => route.fulfill({
            json: {
                status: 'ok',
                packages: [{ name: 'typo3/cms-seo', description: '', isInstalled: false, isProtected: false }],
                localResults: [], sources: [], total: 1, page: 1, perPage: 15, totalPages: 1,
            },
        }));
        await backend.openPackageManager();
        await backend.contentFrame.getByRole('tab', { name: /Search Registry/i }).click();
        await backend.contentFrame.locator('input[type="search"]').fill('seo');
        await backend.contentFrame.getByRole('button', { name: /Install/ }).last().click();

        await expect(backend.modal.locator).toBeVisible({ timeout: 120000 });
        await expect(backend.modal.locator.locator('tbody tr', { hasText: 'typo3/cms-seo' })).toContainText('installing');
        await backend.modal.click({ name: /Cancel/i });
    });

    for (const [name, close] of [
        ['Cancel', async (backend: BackendHelper) => backend.modal.click({ name: /Cancel/i })],
        ['Escape', async (backend: BackendHelper) => backend.page.keyboard.press('Escape')],
        ['the close button', async (backend: BackendHelper) =>
            backend.modal.locator.locator('.modal-header button').first().click()],
    ] as const) {
        test(`Buttons work again after closing the preview with ${name}`, async ({ backend }) => {
            const install = await openSearch(backend);
            await backend.page.route('**/package-manager/require*', (route) => route.fulfill({ json: response() }));

            await install.click();
            await expect(backend.modal.locator).toContainText(PACKAGE);
            await close(backend);
            await expect(backend.modal.locator).toBeHidden();

            await expect(install).toBeEnabled();
            await install.click();
            await expect(backend.modal.locator).toContainText(PACKAGE);
        });
    }

    test('Suggested packages are sent as separate names', async ({ backend }) => {
        const install = await openSearch(backend, { 'vendor/suggested': 'Better together' });
        let body = '';
        await backend.page.route('**/package-manager/require*', (route) => {
            body = route.request().postData() ?? '';
            return route.fulfill({ json: response() });
        });

        await install.click();
        await backend.modal.locator.getByLabel(/vendor\/suggested/).check();
        await backend.modal.click({ name: /^Install$/ });
        await expect(backend.modal.locator).toContainText('Dry Run Preview');

        expect(body).toContain('packages[0]');
        expect(body).toContain('packages[1]');
        expect(body).not.toContain(`${PACKAGE} vendor/suggested`);
    });

    test('A failed follow-up step is not reported as success', async ({ backend }) => {
        const install = await openSearch(backend);
        await backend.page.route('**/package-manager/require*', (route) => route.fulfill({
            json: isDryRun(route.request().postData())
                ? response()
                : response({ dryRun: false, extensionSetupSuccess: false, output: 'Table is locked' }),
        }));

        await install.click();
        await backend.modal.click({ name: /Confirm/ });

        await expect(backend.modal.locator).toContainText('typo3 extension:setup', { timeout: 10000 });
        await expect(backend.modal.locator).toContainText('Table is locked');
        await expect(backend.modal.locator).not.toContainText('typo3 cache:flush');
    });

    test('The result is fetched if a proxy stops waiting', async ({ backend }) => {
        const install = await openSearch(backend);
        await backend.page.route('**/package-manager/require*', (route) => route.fulfill({
            status: 504, contentType: 'text/html', body: '<h1>Gateway Time-out</h1>',
        }));
        let polls = 0;
        await backend.page.route('**/package-manager/operation-result*', (route) => route.fulfill({
            json: ++polls < 2
                ? { status: 'ok', state: 'running', response: null }
                : { status: 'ok', state: 'finished', response: response() },
        }));

        await install.click();

        await expect(backend.modal.locator).toContainText(PACKAGE, { timeout: 20000 });
        expect(polls).toBe(2);
    });

    test('A failed update check is reported', async ({ backend }) => {
        await backend.page.route('**/package-manager/outdated*', (route) => route.fulfill({
            status: 500, json: { status: 'error', message: 'Could not connect to repo.packagist.org' },
        }));
        await backend.openPackageManager();

        await expect(backend.page.getByText('Could not connect to repo.packagist.org')).toBeVisible();
    });
});
