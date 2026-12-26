import type { Locator, Page } from '@playwright/test';
import { test, expect, BackendHelper } from '../fixtures/setup-fixtures';

/**
 * Smoke-tests the dry-run preview modal without actually executing any
 * composer write operation. We search for well-known packages, trigger
 * their Install action, wait for the dry-run preview modal to appear, then
 * cancel or close it.
 *
 * Network access to Packagist is required. If the network is unavailable
 * this test is skipped rather than failed.
 */
test.describe('Package Manager dry-run flow', () => {
    test.beforeEach(async ({ backend }) => {
        await backend.openPackageManager();
    });

    /**
     * Search for the package and press its Install button.
     */
    async function startInstall(backend: BackendHelper, page: Page, packageName: string): Promise<Locator> {
        await backend.contentFrame.getByRole('tab', { name: /Search Registry/i }).click();

        const searchInput = backend.contentFrame.getByRole('searchbox', { name: 'Search packages' });
        await expect(searchInput).toBeVisible();
        // The search starts delayed, so the page can't tell yet whether it is done.
        const searchResponse = page.waitForResponse(/package-manager\/search/, { timeout: 30000 });
        await searchInput.fill(packageName);
        await searchResponse;

        const row = backend.contentFrame.locator('tr', {
            has: backend.contentFrame.getByText(packageName, { exact: true }),
        });
        const installButton = row.getByRole('button', { name: `Install ${packageName}` }).first();
        // The results are rendered shortly after the response.
        await installButton.waitFor({ timeout: 10000 }).catch(() => {});
        test.skip(!(await installButton.isVisible()), 'Package not found (Packagist unreachable).');

        await installButton.click();
        return installButton;
    }

    test('Preview lists the changes of a package with a suggested one, cancel unlocks the buttons', async ({ backend, page }) => {
        const installButton = await startInstall(backend, page, 'georgringer/news');

        const modal = backend.modal.locator;
        await expect(modal.getByText(/Suggested Packages/i)).toBeVisible({ timeout: 60000 });
        const suggestion = modal.locator('.suggestion-checkbox').first();
        const suggestedPackage = await suggestion.inputValue();
        await suggestion.check();
        await modal.locator('.modal-footer button[name="install"]').click();

        await expect(modal.filter({ hasText: /Dry Run/i })).toBeVisible({ timeout: 60000 });
        await expect(modal.locator('code')).toContainText(`require georgringer/news ${suggestedPackage}`);
        await expect(installButton).toBeDisabled();

        // Reads "Close" if the suggested package does not support this TYPO3 version.
        await modal.locator('.modal-footer button[name="cancel"]').click();
        await expect(modal).toBeHidden({ timeout: 15000 });
        await expect(installButton).toBeEnabled();
    });

    test('Closing the preview unlocks the buttons', async ({ backend, page }) => {
        // Has no suggestions, so the preview opens directly.
        const installButton = await startInstall(backend, page, 'georgringer/numbered-pagination');

        const modal = backend.modal.locator;
        await expect(modal.filter({ hasText: /Dry Run/i })).toBeVisible({ timeout: 60000 });
        await expect(modal.locator('tbody tr', { hasText: 'georgringer/numbered-pagination' })).toContainText('Install');

        await modal.locator('.modal-header button').last().click();
        await expect(modal).toBeHidden({ timeout: 15000 });
        await expect(installButton).toBeEnabled();
    });
});
