import { test, expect } from '../fixtures/setup-fixtures';

const ROUTE = '**/package-manager/php-binary*';

test.describe('PHP binary for Composer', () => {
    test('Composer Info shows the detected binary and there is no warning', async ({ backend }) => {
        const response = backend.page.waitForResponse(ROUTE);
        await backend.openPackageManager();
        const php = await (await response).json();
        expect(php.error).toBeNull();

        await backend.contentFrame.getByRole('tab', { name: /Composer Info/i }).click();
        const card = backend.contentFrame.locator('.card', { hasText: 'Composer Binary' });
        await expect(card).toContainText('PHP for Composer', { timeout: 60000 });
        await expect(card).toContainText(php.binary.path);
        await expect(backend.contentFrame.locator('.callout[role="alert"]')).toHaveCount(0);
    });

    test('A missing binary is reported with a pointer to the setting', async ({ backend }) => {
        await backend.page.route(ROUTE, (route) => route.fulfill({
            json: { status: 'ok', webVersion: '8.3.0', binary: null, error: 'Set the "phpBinary" setting.' },
        }));
        await backend.openPackageManager();

        await expect(backend.contentFrame.getByRole('alert')).toContainText('"phpBinary" setting');
    });

    test('A configured binary with another version is reported', async ({ backend }) => {
        await backend.page.route(ROUTE, (route) => route.fulfill({
            json: {
                status: 'ok',
                webVersion: '8.3.0',
                binary: { path: '/opt/php', version: '8.2.0', isCgi: false, isConfigured: true, matchesWebVersion: false },
                error: null,
            },
        }));
        await backend.openPackageManager();

        await expect(backend.contentFrame.getByRole('alert')).toContainText('/opt/php');
        await expect(backend.contentFrame.getByRole('alert')).toContainText('8.2.0');
    });
});
