import { expectNoScrollbar } from '../fixtures/layout';
import { test, expect } from '../fixtures/setup-fixtures';

/**
 * Only harmless commands run for real: the preview of `composer install`,
 * the diagnosis and the rebuild of the autoloader.
 */
test.describe('Package Manager maintenance', () => {
    test('Restoring packages is previewed and stops if nothing is missing', async ({ backend }) => {
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await backend.openPage('Composer Info');
        await frame.getByRole('button', { name: 'Restore packages' }).click({ timeout: 60000 });

        const modal = backend.modal.locator;
        await expect(modal.locator('code')).toContainText('composer install --no-interaction', { timeout: 80000 });
        await expect(modal.getByRole('alert')).toHaveCount(0);
        await modal.locator('button[name="cancel"]').click();
        await expect(frame.getByRole('button', { name: 'Restore packages' })).toBeEnabled();
    });

    test('The autoloader is rebuilt after a confirmation', async ({ backend, page }) => {
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await backend.openPage('Composer Info');
        const button = frame.getByRole('button', { name: 'Rebuild autoloader' });
        await button.click({ timeout: 60000 });
        await expect(backend.modal.locator).toContainText('Packages stay unchanged');
        await expect(backend.modal.locator).toContainText('Composer has no preview for this operation');
        await backend.modal.locator.locator('button[name="cancel"]').click();
        await expect(button).toBeEnabled();

        await button.click();
        await backend.modal.locator.locator('button[name="confirm"]').click();
        await expect(page.locator('body')).toContainText('Rebuild autoloader completed', { timeout: 80000 });
    });

    test('A failed command shows its output', async ({ backend, page }) => {
        await page.route(/package-manager\/maintenance/, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                status: 'ok',
                operation: {
                    id: 'mocked', kind: 'clear-cache', packages: [], dryRun: false, isDone: true, isOwn: true,
                    result: {
                        status: 'error', success: false, command: 'composer clear-cache', output: '', errorOutput: 'Permission denied',
                        parsed: { operations: [], warnings: [], errors: [], summary: 'Failed' },
                    },
                },
            }),
        }));
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await backend.openPage('Composer Info');
        await frame.getByRole('button', { name: 'Clear Composer cache' }).click({ timeout: 60000 });
        await backend.modal.locator.locator('button[name="confirm"]').click();

        await expect(backend.modal.locator.filter({ hasText: 'Permission denied' })).toBeVisible();
    });

    test('The diagnosis lists its findings', async ({ backend }) => {
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await backend.openPage('Composer Info');
        await frame.getByRole('button', { name: 'Run diagnosis' }).click({ timeout: 60000 });

        const diagnosis = frame.locator('typo3-package-manager-composer-diagnosis');
        await expect(diagnosis).toContainText(/\d+ of \d+ checks passed/, { timeout: 80000 });
        await diagnosis.getByText('Show all output').click();
        const output = diagnosis.getByRole('region', { name: 'Output' });
        await expect(output).toContainText('Checking composer.json');
        await expectNoScrollbar(output);
    });

    test('Unmet requirements are named', async ({ backend, page }) => {
        await page.route(/package-manager\/composer-checks/, async (route) => {
            const response = await route.fetch();
            const data = await response.json();
            data.checks.unmetRequirements = [
                { name: 'ext-nope', version: 'n/a', isMissing: true, constraint: '*', source: 'vendor/package' },
            ];
            await route.fulfill({ response, json: data });
        });
        await backend.openPackageManager();
        await backend.openPage('Composer Info');

        await expect(backend.contentFrame.locator('typo3-package-manager-composer-info'))
            .toContainText('ext-nope is missing, vendor/package requires *', { timeout: 60000 });
    });

    test('Composer Info is shown before Composer has finished its checks', async ({ backend, page }) => {
        let failed = false;
        await page.route(/package-manager\/composer-checks/, async (route) => {
            if (failed) {
                await route.continue();
                return;
            }
            failed = true;
            await expect(panel).toContainText('Composer is checking…');
            await expect(panel.getByRole('button', { name: 'Restore packages' })).toBeEnabled();
            await route.fulfill({ status: 500, contentType: 'application/json', body: '{"status":"error","message":"Broken by the test"}' });
        });
        const panel = backend.contentFrame.locator('typo3-package-manager-composer-info');
        await backend.openPackageManager();
        await backend.openPage('Composer Info');

        await expect(panel.getByRole('alert')).toContainText('Broken by the test');
        await panel.getByRole('button', { name: 'Try again' }).click();
        await expect(panel.getByRole('alert')).toHaveCount(0);
        await expect(panel).toContainText('ext-json', { timeout: 60000 });
    });

    test('Composer is only downloaded after a confirmation that names the path', async ({ backend, page }) => {
        const path = '/var/www/html/vendor/bin/composer.phar';
        let isDownloaded = false;
        await page.route(/package-manager\/composer-info/, async (route) => {
            const response = await route.fetch();
            const data = await response.json();
            if (!isDownloaded) {
                data.info = { ...data.info, composerAvailable: false, downloadPath: path, binaryInfo: undefined };
            } else {
                data.info.binaryInfo.isDownloaded = true;
            }
            await route.fulfill({ response, json: data });
        });
        await page.route(/package-manager\/download-composer/, async (route) => {
            isDownloaded = true;
            await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ status: 'ok', path }) });
        });
        await backend.openPackageManager();
        const panel = backend.contentFrame.locator('typo3-package-manager-composer-info');
        await backend.openPage('Composer Info');
        await panel.getByRole('button', { name: 'Download Composer' }).click({ timeout: 60000 });
        await expect(backend.modal.locator).toContainText(path);
        expect(isDownloaded).toBe(false);
        await backend.modal.locator.locator('button[name="download"]').click();

        await expect(panel.getByRole('button', { name: 'Update Composer' })).toBeVisible({ timeout: 60000 });
        await expect(panel).toContainText(/\d{4} \(.+\)/);
    });

    test('Reinstalling a package needs a confirmation', async ({ backend }) => {
        await backend.openPackageManager();
        await backend.contentFrame.getByRole('button', { name: 'Show details of b13/container' }).click();
        await backend.modal.locator.getByRole('button', { name: 'Reinstall package' }).click({ timeout: 60000 });

        const confirm = backend.modal.locator.filter({ hasText: 'Reinstall: b13/container' });
        await expect(confirm).toContainText('Changes made to its files are lost');
        await confirm.locator('button[name="cancel"]').click();
        await expect(backend.contentFrame.getByRole('button', { name: 'Show details of b13/container' })).toBeEnabled();
    });

    test('A package can be installed for development only', async ({ backend, page }) => {
        const bodies: string[] = [];
        await page.route(/package-manager\/require(\?|$)/, async (route) => {
            bodies.push(route.request().postData() ?? '');
            await route.fulfill({ status: 409, contentType: 'application/json', body: '{"status":"error","message":"Stopped by the test"}' });
        });
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await backend.openPage('Search Registry');
        await frame.getByLabel('Install for development only').check();
        await frame.getByRole('searchbox', { name: 'Search packages' }).fill('numbered-pagination');
        await frame.getByRole('button', { name: 'Install georgringer/numbered-pagination' }).click({ timeout: 60000 });

        await expect(page.locator('body')).toContainText('Stopped by the test', { timeout: 60000 });
        expect(bodies[0]).toMatch(/dev\W+(true|1)/);
    });

    test('Raising the minimum versions is previewed', async ({ backend }) => {
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await backend.openPage('Composer Info');
        await frame.getByRole('button', { name: 'Raise minimum versions' }).click({ timeout: 60000 });

        const modal = backend.modal.locator;
        await expect(modal.locator('code')).toContainText('composer bump --no-interaction', { timeout: 80000 });
        await expect(modal.locator('tbody tr', { hasText: 'b13/container' })).toContainText(/\^\d/);
        await modal.locator('button[name="cancel"]').click();
        await expect(modal).toBeHidden();
    });

    test('Licenses and funding links are listed', async ({ backend }) => {
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await backend.openPage('Composer Info');
        await frame.getByRole('button', { name: 'Show licenses' }).click({ timeout: 60000 });

        const licenses = frame.locator('typo3-package-manager-licenses');
        await expect(licenses.getByRole('row', { name: /b13\/container/ })).toContainText('GPL-2.0-or-later', { timeout: 80000 });
        await expect(licenses).toContainText(/MIT \(\d+\)/);
        await expect(licenses.locator('a[href^="https://"]').first()).toBeVisible();

        // The page scrolls, not the table, and its header stays visible.
        await expectNoScrollbar(licenses.locator('.pm-sticky-table'));
        const lastLink = licenses.getByRole('link').last();
        // Without animation, which would still run when the link gets the focus.
        await licenses.getByRole('row').last().evaluate((row) => row.scrollIntoView({ behavior: 'instant', block: 'end' }));
        await expect(licenses.getByRole('columnheader', { name: 'License' })).toBeInViewport({ ratio: 0.95 });
        await lastLink.focus();
        const [link, header] = [(await lastLink.boundingBox())!, (await licenses.getByRole('columnheader').first().boundingBox())!];
        expect(link.y).toBeGreaterThanOrEqual(header.y + header.height);
    });

    test('The readiness for the next TYPO3 version is checked', async ({ backend }) => {
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await backend.openPage('Composer Info');
        await frame.getByRole('button', { name: 'Check readiness' }).click({ timeout: 60000 });

        const readiness = frame.locator('typo3-package-manager-upgrade-readiness');
        await expect(readiness).toContainText(/\d+ of \d+ packages that need TYPO3 allow version \d+/, { timeout: 80000 });
        await expect(readiness.getByRole('row', { name: /^ochorocho\/package-manager / })).toContainText('Ready');
        await expect(readiness.getByRole('row', { name: /^typo3\/cms-core / })).toHaveCount(0);
        await expect(readiness).toContainText('MB of free disk space');
        await expect(readiness).toContainText(/upgrade wizards/i);
        await expect(readiness.locator('pre')).toContainText(/composer require .*"typo3\/cms-core:/);
        await expect(readiness.locator('pre')).not.toContainText('ochorocho/package-manager');
        await expectNoScrollbar(readiness.locator('pre'));
    });

    test('The upgrade can only be previewed if it is not allowed', async ({ backend, page }) => {
        const bodies: string[] = [];
        await page.route(/package-manager\/upgrade-readiness/, (route) => route.fulfill({ json: { status: 'ok', readiness: {
            major: 15, version: 'v15.4.1', isReleased: true, php: { version: '8.5.0', constraint: '^8.5', isMet: true }, missingExtensions: [],
            freeSpace: { megabytes: 100, isMet: false }, wizards: [{ identifier: 'first', title: 'First wizard', description: '', question: null }],
            packages: [{ name: 'a/b', version: '1.0.0', constraint: '^14', status: 'update', newVersion: '2.0.0' }],
            upgrade: { packages: ['typo3/cms-core:^15.4', 'a/b'], commands: ['composer require "typo3/cms-core:^15.4" a/b --with-all-dependencies'], isAllowed: false, continue: [], restore: [] },
        } } }));
        await page.route(/package-manager\/require(\?|$)/, async (route) => {
            bodies.push(decodeURIComponent(route.request().postData() ?? ''));
            await route.fulfill({ json: { status: 'ok', operation: {
                id: 'mocked-upgrade', kind: 'require', packages: [], dryRun: true, isDone: true, isOwn: true,
                result: {
                    status: 'ok', success: true, command: 'composer require', output: '', errorOutput: '', localChanges: {},
                    parsed: { operations: [{ action: 'updating', package: 'typo3/cms-core', version: '14', newVersion: '15' }], warnings: [], errors: [], summary: '1 to update' },
                },
            } } });
        });
        await backend.openPackageManager();
        await backend.openPage('Composer Info');
        await backend.contentFrame.getByRole('button', { name: 'Check readiness' }).click({ timeout: 60000 });
        const readiness = backend.contentFrame.locator('typo3-package-manager-upgrade-readiness');
        await expect(readiness).toContainText('First wizard');
        await expect(readiness.locator('.pm-sticky-table')).toBeVisible();
        await expect(readiness).toContainText('only upgrades in the Development context');
        await expect(readiness.locator('button[name="upgrade"]')).toHaveCount(0);
        await readiness.getByRole('button', { name: 'Preview changes' }).click();

        const modal = backend.modal.locator;
        await expect(modal).toContainText('typo3/cms-core', { timeout: 60000 });
        await expect(modal.locator('button[name="confirm"]')).toHaveCount(0);
        expect(bodies).toHaveLength(1);
        expect(bodies[0]).toContain('typo3/cms-core:^15.4');
        await modal.locator('button[name="cancel"]').click();
        await expect(readiness.getByRole('button', { name: 'Preview changes' })).toBeEnabled();
    });

    test('The preview warns about changed files', async ({ backend, page }) => {
        await page.route(/package-manager\/remove(\?|$)/, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                status: 'ok',
                operation: {
                    id: 'mocked', kind: 'remove', packages: ['b13/container'], dryRun: true, isDone: true, isOwn: true,
                    result: {
                        status: 'ok', success: true, command: 'composer remove', output: '', errorOutput: '',
                        parsed: { operations: [{ action: 'removing', package: 'b13/container', version: '3' }], warnings: [], errors: [], summary: '1 to remove' },
                        localChanges: { 'b13/container': ['./Classes/Changed.php'] },
                    },
                },
            }),
        }));
        await backend.openPackageManager();
        await backend.contentFrame.getByRole('button', { name: 'Remove b13/container' }).click();

        await expect(backend.modal.locator.locator('.callout-warning', { hasText: 'Changed files will be overwritten' }))
            .toContainText('b13/container: ./Classes/Changed.php', { timeout: 60000 });
        await backend.modal.locator.locator('button[name="cancel"]').click();
    });

    test('Only the operation of the preview is confirmed', async ({ backend, page }) => {
        const bodies: string[] = [];
        await page.route(/package-manager\/remove(\?|$)/, async (route) => {
            bodies.push(route.request().postData() ?? '');
            await route.fulfill(bodies.length > 1 ? {
                status: 409, contentType: 'application/json', body: '{"status":"error","message":"Stopped by the test"}',
            } : {
                contentType: 'application/json',
                body: JSON.stringify({
                    status: 'ok',
                    operation: {
                        id: 'mocked-preview', kind: 'remove', packages: ['b13/container'], dryRun: true, isDone: true, isOwn: true,
                        result: {
                            status: 'ok', success: true, command: 'composer remove', output: '', errorOutput: '', localChanges: {},
                            parsed: { operations: [{ action: 'removing', package: 'b13/container', version: '3' }], warnings: [], errors: [], summary: '1 to remove' },
                        },
                    },
                }),
            });
        });
        await backend.openPackageManager();
        await backend.contentFrame.getByRole('button', { name: 'Remove b13/container' }).click();
        await backend.modal.locator.locator('button[name="confirm"]').click({ timeout: 60000 });

        await expect(page.locator('body')).toContainText('Stopped by the test', { timeout: 60000 });
        expect(bodies[1]).toContain('mocked-preview');
    });

    test('The search only offers updates that can be installed', async ({ backend, page }) => {
        const result = (name: string) => ({ name, description: '', type: '', isInstalled: true, installedVersion: '1.0.0', isProtected: false, source: 'local' });
        await page.route(/package-manager\/search/, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                status: 'ok', packages: [], localResults: ['vendor/update', 'vendor/blocked', 'vendor/current'].map(result),
                sources: [], failures: [], total: 0, page: 1, perPage: 15, totalPages: 0,
            }),
        }));
        await page.route(/package-manager\/outdated/, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                status: 'ok',
                outdated: {
                    'vendor/update': { current: '1.0.0', latest: '2.0.0', latestStatus: 'update-possible', installable: 'dev-main bc5dc84' },
                    'vendor/blocked': { current: '1.0.0', latest: '2.0.0', latestStatus: 'update-possible', installable: null },
                },
            }),
        }));
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await backend.openPage('Search Registry');
        await frame.getByRole('searchbox', { name: 'Search packages' }).fill('vendor');

        const panel = frame.locator('typo3-package-manager-search-panel');
        const update = panel.getByRole('button', { name: 'Update to dev-main bc5dc84: vendor/update' });
        await expect(update).toHaveText('Update to dev-main bc5dc84', { timeout: 30000 });
        // The text stays in one line.
        await expect(update).toHaveCSS('white-space', 'nowrap');
        await expect(panel.locator('tbody tr')).toHaveCount(3);
        await expect(panel.locator('tbody button')).toHaveCount(1);
    });

    test('A failed search is shown together with the other results', async ({ backend, page }) => {
        let localResults = [{ name: 'vendor/news', description: 'News', source: 'works', otherSources: ['packagist.org'], isInstalled: false, isProtected: false }];
        await page.route(/package-manager\/search/, (route) => route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                status: 'ok', packages: [], localResults, sources: [], total: 0, page: 1, perPage: 15, totalPages: 0,
                failures: [{ label: 'broken', httpStatus: 401 }, { label: 'Packagist.org', httpStatus: null }],
            }),
        }));
        await backend.openPackageManager();
        const frame = backend.contentFrame;
        await backend.openPage('Search Registry');
        await frame.getByRole('searchbox', { name: 'Search packages' }).fill('news');

        const panel = frame.locator('typo3-package-manager-search-panel');
        await expect(panel.getByRole('alert')).toContainText('broken (HTTP status 401), Packagist.org', { timeout: 30000 });
        await expect(panel.getByText('vendor/news')).toBeVisible();
        await expect(panel.locator('tbody .badge')).toHaveText(['works', 'packagist.org']);

        localResults = [];
        await panel.getByRole('button', { name: 'Try again' }).click();
        await expect(panel.getByText('vendor/news')).toBeHidden();
        await expect(panel.getByRole('alert')).toBeVisible();
        await expect(panel.getByText(/No packages found/)).toHaveCount(0);
    });
});
