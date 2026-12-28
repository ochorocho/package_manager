import { test, expect } from '../fixtures/setup-fixtures';

/**
 * Exercises the Repositories tab: add a composer repository, confirm it
 * appears in the list, then remove it. The URL has no repository, so it is
 * only added on request.
 */
test.describe('Package Manager repositories', () => {
    const repoName = `e2e-repo-${Date.now()}`;
    const repoUrl = 'https://example.com/composer';

    test.beforeEach(async ({ backend }) => {
        await backend.openPackageManager();
        await backend.contentFrame.getByRole('tab', { name: /Repositories/i }).click();
        await expect(
            backend.contentFrame.locator('.card-title', { hasText: /Configured Repositories/i })
        ).toBeVisible({ timeout: 15000 });
    });

    test('Add a composer repository and remove it again', async ({ backend }) => {
        // Open the Add Repository modal
        await backend.contentFrame.getByRole('button', { name: /Add Repository/i }).click();

        const modal = backend.modal.locator;
        await expect(modal).toBeVisible({ timeout: 10000 });

        await modal.locator('#repo-name').fill(repoName);
        await modal.locator('#repo-type').selectOption('composer');
        const url = modal.locator('#repo-url');
        await url.fill(repoUrl);
        await backend.modal.click({ name: /Add Repository/i });
        await expect(modal.locator('#repo-url-error')).toBeVisible({ timeout: 30000 });
        const force = modal.getByRole('button', { name: 'Add anyway' });
        await expect(force).toBeVisible();

        // The answer belongs to the checked URL.
        await url.fill(`${repoUrl}/other`);
        await expect(force).toBeHidden();
        await url.fill(repoUrl);
        await backend.modal.click({ name: /Add Repository/i });
        await force.click({ timeout: 30000 });
        await expect(modal).toBeHidden({ timeout: 15000 });

        // Repository should appear in the list
        const row = backend.contentFrame.locator('tr', { hasText: repoName });
        await expect(row).toBeVisible({ timeout: 15000 });
        await expect(row).toContainText(repoUrl);

        // Remove: click the row's remove icon → confirm in the modal.
        await row.getByRole('button', { name: `Remove repository ${repoName}` }).click();
        await expect(modal).toBeVisible({ timeout: 10000 });
        await expect(modal).toContainText(repoName);
        await backend.modal.click({ name: /^Remove$/i });
        await expect(modal).toBeHidden({ timeout: 15000 });
        await expect(row).toBeHidden({ timeout: 15000 });
    });

    test('Invalid input is marked at the field and the modal stays open', async ({ backend }) => {
        await backend.contentFrame.getByRole('button', { name: /Add Repository/i }).click();
        const modal = backend.modal.locator;
        const name = modal.getByLabel('Repository Name');
        await name.fill('not valid!');
        await backend.modal.click({ name: /Add Repository/i });

        await expect(name).toHaveAttribute('aria-invalid', 'true');
        await expect(name).toBeFocused();
        await expect(name).toHaveValue('not valid!');
        await expect(modal.locator('#repo-url-error')).toBeVisible();
    });

    test('A directory that does not exist is rejected at the field', async ({ backend }) => {
        await backend.contentFrame.getByRole('button', { name: /Add Repository/i }).click();
        const modal = backend.modal.locator;
        await modal.getByLabel('Repository Name').fill('e2e-missing');
        await modal.getByLabel('Type').selectOption('path');
        const path = modal.getByLabel('URL / Path');
        await path.fill('e2e-missing/*');
        await backend.modal.click({ name: /Add Repository/i });

        await expect(modal.locator('#repo-url-error')).toHaveText('The directory "e2e-missing" was not found in the project');
        await expect(path).toBeFocused();
        await expect(path).toHaveValue('e2e-missing/*');
        await expect(modal.getByRole('alert')).toHaveCount(0);

        // A directory without package is no mistake, but worth a hint.
        await path.fill('config');
        await backend.modal.click({ name: /Add Repository/i });
        await expect(modal).toBeHidden({ timeout: 15000 });
        await expect(backend.page.getByText('There is no package in "config" yet')).toBeVisible();

        await backend.contentFrame.getByRole('button', { name: 'Remove repository e2e-missing' }).click();
        await backend.modal.click({ name: /^Remove$/i });
        await expect(modal).toBeHidden({ timeout: 15000 });
    });

    test('A failed request keeps the input', async ({ backend, page }) => {
        await page.route(/package-manager\/add-repository/, (route) => route.fulfill({
            status: 409,
            contentType: 'application/json',
            body: JSON.stringify({ status: 'error', message: 'Another operation is running' }),
        }));
        await backend.contentFrame.getByRole('button', { name: /Add Repository/i }).click();
        const modal = backend.modal.locator;
        await modal.getByLabel('Repository Name').fill('e2e-kept');
        await modal.getByLabel('URL / Path').fill(repoUrl);
        await backend.modal.click({ name: /Add Repository/i });

        await expect(modal.getByRole('alert')).toContainText('Another operation is running');
        await expect(modal.getByLabel('Repository Name')).toHaveValue('e2e-kept');
        await expect(modal.locator('button[name="add"]')).toBeEnabled();
    });
});
