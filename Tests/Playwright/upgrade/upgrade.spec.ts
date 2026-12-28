import { test, expect } from '../fixtures/setup-fixtures';

test('TYPO3 is upgraded in the module, and wizards run after it', async ({ backend, page }) => {
    await backend.openPackageManager();
    await backend.openPage('Composer Info');
    const frame = backend.contentFrame;
    const modal = backend.modal.locator;
    await frame.getByRole('button', { name: 'Check readiness' }).click({ timeout: 60000 });
    await frame.getByRole('button', { name: 'Upgrade to TYPO3 15' }).click({ timeout: 120000 });

    // Preview
    // Composer downloads all packages to look for changed files if its cache is empty.
    await expect(modal).toContainText('typo3/cms-core', { timeout: 200000 });
    await modal.locator('button[name="confirm"]').click();

    // The way back is shown before anything changes, and a backup is needed.
    const start = modal.locator('button[name="start-upgrade"]');
    await expect(start).toBeDisabled();
    await expect(modal).toContainText("cp 'var/package_manager/before-upgrade/composer.lock' composer.lock");
    await expect(modal).toContainText('vendor/bin/typo3 extension:setup');
    await modal.getByRole('checkbox', { name: 'I have a backup' }).check();

    // The page of the old version is loaded again by itself.
    const reload = page.waitForEvent('load', { timeout: 300000 });
    await start.click();
    await reload;
    await backend.verifySudoMode();
    const progress = frame.locator('typo3-package-manager-upgrade-progress');
    await expect(progress).toContainText(/TYPO3 was upgraded from 14\.3\.\d+ to 15\./, { timeout: 60000 });

    // A wizard with its question
    await progress.getByRole('button', { name: 'Run Wizard with a question' }).click();
    await expect(modal).toContainText('The default answer is no.');
    await expect(modal.getByRole('button', { name: 'No, skip it' })).toBeVisible();
    await modal.getByRole('button', { name: 'Yes, create it' }).click();
    await expect(progress).toContainText('All upgrade wizards of the current version are done.', { timeout: 60000 });

    await progress.getByRole('button', { name: 'Update reference index' }).click();
    await expect(progress.getByRole('button', { name: 'Update reference index' })).toBeDisabled();
    await expect(progress.getByRole('button', { name: 'Update reference index' })).toBeEnabled({ timeout: 60000 });
    await expect(progress.getByRole('link', { name: /Analyze Database Structure/ })).toHaveAttribute('href', /maintenance/);

    await progress.getByRole('button', { name: 'Close this upgrade' }).click();
    await expect(progress).toBeEmpty();

    // The module works in the new version.
    await backend.openPage('Installed Packages');
    await expect(frame.getByRole('row', { name: /typo3\/cms-core/ })).toContainText('dev-main', { timeout: 60000 });
});
