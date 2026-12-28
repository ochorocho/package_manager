import type { Locator } from '@playwright/test';
import { test, expect, BackendHelper } from '../fixtures/setup-fixtures';

const COMMANDS = { continue: ['vendor/bin/typo3 extension:setup'], restore: ['composer install'] };

/**
 * A real upgrade is tested in Tests/Playwright/upgrade.
 */
async function openWithUpgrade(backend: BackendHelper, upgrade: object | null, steps: string[] = []): Promise<Locator> {
    await backend.page.route(/package-manager\/upgrade-state(\?|$)/, (route) => route.fulfill({
        json: { status: 'ok', upgrade: upgrade && { from: '14.3.14', version: '15.4.1', isRunning: false, isInterrupted: false, wizards: [], modules: {}, ...COMMANDS, ...upgrade } },
    }));
    await backend.page.route(/package-manager\/upgrade-step(\?|$)/, async (route) => {
        steps.push(decodeURIComponent(route.request().postData() ?? ''));
        await route.fulfill({ status: 409, json: { status: 'error', message: 'Mocked' } });
    });
    await backend.openPackageManager();
    await backend.openPage('Composer Info');
    return backend.contentFrame.locator('typo3-package-manager-upgrade-progress');
}

test('Nothing is shown without an upgrade', async ({ backend }) => {
    const progress = await openWithUpgrade(backend, null);

    await expect(backend.contentFrame.getByRole('button', { name: 'Restore packages' })).toBeVisible({ timeout: 60000 });
    await expect(progress).toBeEmpty();
});

test('An upgrade that failed after Composer can be continued', async ({ backend }) => {
    const steps: string[] = [];
    const progress = await openWithUpgrade(backend, { step: 'setup', isFailed: true }, steps);

    await expect(progress).toContainText('The upgrade from TYPO3 14.3.14 is not complete', { timeout: 60000 });
    await expect(progress).toContainText('extensions could not be set up');
    await expect(progress).toContainText('composer install');
    await progress.getByRole('button', { name: 'Continue upgrade' }).click();

    await expect.poll(() => steps).toHaveLength(1);
    expect(steps[0]).toContain('upgrade-continue');
});

test('An upgrade that stopped in Composer can only be reverted', async ({ backend }) => {
    const progress = await openWithUpgrade(backend, { step: 'composer', isFailed: false, isInterrupted: true });

    await expect(progress).toContainText('Composer did not finish', { timeout: 60000 });
    await expect(progress.getByRole('button', { name: 'Close this upgrade' })).toBeDisabled();
    await expect(progress).toContainText('composer install');
    await expect(progress.getByRole('button', { name: 'Continue upgrade' })).toHaveCount(0);
});

test('An upgrade that failed in Composer can be closed', async ({ backend }) => {
    const progress = await openWithUpgrade(backend, { step: 'composer', isFailed: true });

    await expect(progress).toContainText('are the old ones again', { timeout: 60000 });
    await expect(progress.getByRole('button', { name: 'Close this upgrade' })).toBeEnabled();
});

test('The answer to a wizard is sent, and a required one can not be denied', async ({ backend }) => {
    const steps: string[] = [];
    const question = { title: 'Delete it?', message: 'It is gone then.', confirm: 'Yes, delete', deny: 'No, keep' };
    const progress = await openWithUpgrade(backend, { step: 'done', isFailed: false, wizards: [
        { identifier: 'optional', title: 'Optional wizard', description: '', question: { ...question, isRequired: false } },
        { identifier: 'required', title: 'Required wizard', description: '', question: { ...question, isRequired: true } },
    ] }, steps);
    const modal = backend.modal.locator;

    await progress.getByRole('button', { name: 'Run Required wizard' }).click({ timeout: 60000 });
    await expect(modal.getByRole('button', { name: 'Yes, delete' })).toBeVisible();
    await expect(modal.getByRole('button', { name: 'No, keep' })).toHaveCount(0);
    await modal.locator('button[name="cancel"]').click();
    await expect(modal).toHaveCount(0);

    await progress.getByRole('button', { name: 'Run Optional wizard' }).click();
    await modal.getByRole('button', { name: 'No, keep' }).click();

    await expect.poll(() => steps).toHaveLength(1);
    expect(steps[0]).toMatch(/optional/);
    expect(steps[0]).toMatch(/denyWizard.*(true|1)/s);
});
