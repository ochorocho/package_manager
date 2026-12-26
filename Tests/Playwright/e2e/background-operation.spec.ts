import type { Page } from '@playwright/test';
import { test, expect } from '../fixtures/setup-fixtures';

/**
 * Operations run in the background on the server. These tests simulate its
 * answers, so nothing is installed.
 */
const running = {
    id: 'mocked', kind: 'update', packages: ['vendor/package'], dryRun: false, isDone: false, isOwn: true, result: null,
};
const finished = {
    ...running,
    isDone: true,
    result: {
        status: 'ok', success: true, command: 'composer update', output: '', errorOutput: '',
        parsed: { operations: [], warnings: [], errors: [], summary: '' },
        extensionSetupRan: true, extensionSetupSuccess: true, cacheFlushRan: true, cacheFlushSuccess: true,
    },
};

/**
 * Answer the status requests. The returned function changes the answer, 'error' lets them fail.
 */
async function mockStatus(page: Page, answer: object | 'error'): Promise<(next: object | 'error') => void> {
    await page.route(/package-manager\/operation(\?|$)/, (route) => answer === 'error'
        ? route.fulfill({ status: 503, body: 'Service unavailable' })
        : route.fulfill({ contentType: 'application/json', body: JSON.stringify({ status: 'ok', operation: answer }) }));
    return (next) => { answer = next; };
}

test('A running operation is shown again after a reload, and its result too', async ({ backend, page }) => {
    const setAnswer = await mockStatus(page, running);
    await backend.openPackageManager();
    const frame = backend.contentFrame;

    await expect(frame.locator('.callout-info')).toContainText('Update: vendor/package');
    await expect(frame.getByRole('button', { name: 'Refresh' })).toBeDisabled();

    setAnswer(finished);
    await expect(page.locator('body')).toContainText('Update completed', { timeout: 15000 });
    await expect(frame.locator('.callout-info')).toHaveCount(0);
    await expect(frame.getByRole('button', { name: 'Refresh' })).toBeEnabled();

    // It is shown once only.
    await backend.gotoModule('package_manager');
    await expect(frame.locator('typo3-package-manager-installed-list tbody tr').first()).toBeVisible();
    await expect(page.locator('body')).not.toContainText('Update completed', { timeout: 15000 });
});

test('A server that does not answer for a while does not end the operation', async ({ backend, page }) => {
    const setAnswer = await mockStatus(page, running);
    await backend.openPackageManager();
    const progress = backend.contentFrame.locator('.callout-info');
    await expect(progress).toContainText('Update: vendor/package');

    setAnswer('error');
    await expect(progress).toContainText('does not answer at the moment');
    setAnswer(running);
    await expect(progress).toContainText('Update: vendor/package');
    setAnswer(finished);
    await expect(page.locator('body')).toContainText('Update completed', { timeout: 15000 });
});

test('The result of an aborted operation names the reason', async ({ backend, page }) => {
    await mockStatus(page, {
        ...finished,
        result: {
            ...finished.result, status: 'error', success: false, errorOutput: 'The reason\nPHP Fatal error',
            parsed: { operations: [], warnings: [], errors: ['The reason'], summary: 'Failed' },
        },
    });
    await backend.openPackageManager();

    await expect(backend.modal.locator).toContainText('The reason');
    await expect(backend.modal.locator).toContainText('PHP Fatal error');
});
