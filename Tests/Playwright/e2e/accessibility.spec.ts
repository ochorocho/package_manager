import AxeBuilder from '@axe-core/playwright';
import type { Page } from '@playwright/test';
import { expectNoScrollbar } from '../fixtures/layout';
import { test, expect } from '../fixtures/setup-fixtures';

/**
 * Automated WCAG 2.1 A/AA checks of everything this extension renders, in
 * light and dark mode, plus the keyboard patterns axe can't check.
 */
async function expectNoViolations(page: Page, scope: string[]): Promise<void> {
    const { violations } = await new AxeBuilder({ page })
        .include(scope)
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
        .analyze();
    expect(violations.map(({ id, nodes }) => ({ id, nodes: nodes.map(({ html, failureSummary }) => ({ html, failureSummary })) }))).toEqual([]);
}

const MODULE = ['iframe[name="list_frame"]', 'typo3-package-manager'];

for (const colorScheme of ['light', 'dark'] as const) {
    test.describe(`Accessibility in ${colorScheme} mode`, () => {
        test('All tabs and the credentials form', async ({ backend, page }) => {
            test.setTimeout(180_000);
            await backend.openPackageManager();
            const frame = backend.contentFrame;
            // The backend follows the user's setting, so switch the open pages only.
            for (const root of [page.locator('html'), frame.locator('html')]) {
                await root.evaluate((html, scheme) => { html.dataset.colorScheme = scheme; }, colorScheme);
                await expect(root).toHaveCSS('color-scheme', new RegExp(colorScheme));
            }

            await expect(frame.locator('typo3-package-manager-installed-list tbody tr').first()).toBeVisible();
            await expect(frame.locator('typo3-package-manager-security-audit')).toContainText(/security problem/, { timeout: 60000 });
            await expectNoViolations(page, MODULE);
            await frame.getByRole('button', { name: 'Show details of typo3/cms-info' }).click();
            await expect(backend.modal.locator.getByText(/Your project/).first()).toBeVisible({ timeout: 60000 });
            await expectNoViolations(page, ['typo3-backend-modal .modal-body']);
            await backend.modal.locator.locator('button[name="close"]').click();
            await expect(backend.modal.locator).toBeHidden();

            await frame.getByRole('tab', { name: 'Search Registry' }).click();
            await frame.getByRole('searchbox', { name: 'Search packages' }).fill('news');
            await expect(frame.locator('typo3-package-manager-search-panel tbody tr').first()).toBeVisible({ timeout: 30000 });
            await expectNoViolations(page, MODULE);

            await frame.getByRole('tab', { name: 'Composer Info' }).click();
            await expect(frame.getByText('Protected Packages')).toBeVisible({ timeout: 60000 });
            await expectNoViolations(page, MODULE);

            await frame.getByRole('tab', { name: 'Dependency Tree' }).click();
            await expect(frame.getByRole('treeitem').first()).toBeVisible({ timeout: 60000 });
            await expectNoViolations(page, MODULE);

            await frame.getByRole('tab', { name: 'Repositories' }).click();
            await frame.getByRole('button', { name: 'Add Credentials' }).click();
            await expect(backend.modal.locator.getByLabel('Password')).toBeVisible();
            await backend.modal.click({ name: /Save Credentials/ });
            await expect(backend.modal.locator.locator('#auth-host-error')).toBeVisible();
            await expectNoViolations(page, ['typo3-backend-modal .modal-body']);
        });
    });
}

test('Tabs and the dependency tree work with the keyboard', async ({ backend, page }) => {
    await backend.openPackageManager();
    const frame = backend.contentFrame;

    await frame.getByRole('tab', { name: 'Installed Packages' }).focus();
    for (let i = 0; i < 3; i++) {
        await page.keyboard.press('ArrowRight');
    }
    const treeTab = frame.getByRole('tab', { name: 'Dependency Tree' });
    await expect(treeTab).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(treeTab).toHaveAttribute('aria-selected', 'true');

    const parent = frame.locator('[role="treeitem"][aria-level="1"][aria-expanded="false"]').first();
    await expect(parent).toBeVisible({ timeout: 60000 });
    const key = await parent.getAttribute('data-key');
    const node = frame.locator(`[data-key="${key}"]`);
    await node.focus();
    await page.keyboard.press('ArrowRight');
    await expect(node).toHaveAttribute('aria-expanded', 'true');
    await page.keyboard.press('ArrowRight');
    await expect(node.getByRole('treeitem').first()).toBeFocused();
    await page.keyboard.press('ArrowLeft');
    await expect(node).toBeFocused();
    await page.keyboard.press('ArrowLeft');
    await expect(node).toHaveAttribute('aria-expanded', 'false');
});

test('Search and active tab survive tab changes and a reload', async ({ backend }) => {
    await backend.openPackageManager();
    const frame = backend.contentFrame;
    const search = frame.getByRole('searchbox', { name: 'Search packages' });

    await frame.getByRole('tab', { name: 'Search Registry' }).click();
    await search.fill('news');
    await frame.getByRole('tab', { name: 'Installed Packages' }).click();
    await expect(search).toBeHidden();
    await frame.getByRole('tab', { name: 'Search Registry' }).click();
    await expect(search).toHaveValue('news');

    // Give the delayed search time to start, it stores the query.
    await expect(frame.locator('typo3-package-manager-search-panel tbody tr').first()).toBeVisible({ timeout: 30000 });
    await backend.gotoModule('package_manager');
    await expect(search).toHaveValue('news', { timeout: 20000 });
});

test('Installed packages can be filtered', async ({ backend }) => {
    await backend.openPackageManager();
    const list = backend.contentFrame.locator('typo3-package-manager-installed-list');
    await expect(list.locator('tbody tr').first()).toBeVisible();

    await list.getByRole('searchbox').fill('cms-core');
    await expect(list.locator('tbody tr')).toHaveCount(1);
    await list.getByRole('searchbox').fill('no-such-package');
    await expect(list.getByText('No installed package matches the filter.')).toBeVisible();
});

/**
 * One word per color, as text and as background.
 */
const ALL_COLORS = [0, 1, 2, 3, 4, 5, 6, 7].map((n) => `\x1b[3${n}mtext\x1b[39m \x1b[4${n}mbackground\x1b[49m`).join(' ');

test('A failed dry run shows the reason and can not be confirmed', async ({ backend, page }) => {
    await page.route(/package-manager\/remove(\?|$)/, (route) => route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({
            status: 'ok',
            operation: {
                id: 'mocked', kind: 'remove', packages: ['a/b'], dryRun: true, isDone: true, isOwn: false,
                result: {
                    status: 'error',
                    success: false,
                    command: 'composer remove a/b --dry-run',
                    output: '',
                    errorOutput: `\x1b[32mFirst line\x1b[39m\n<b>Second</b> line\n${ALL_COLORS}\n${'long'.repeat(100)}\n${'\nmore'.repeat(50)}\n\n\x1b[32mremove [--dev] [--dry-run]\x1b[39m\n`,
                    parsed: { operations: [], warnings: [], errors: ['The reason'], summary: '' },
                },
            },
        }),
    }));
    await backend.openPackageManager();
    await backend.contentFrame.getByRole('button', { name: /^Remove / }).first().click();

    const modal = backend.modal.locator;
    await expect(modal.getByRole('alert')).toContainText('The reason');
    await expect(modal.locator('button[name="cancel"]')).toBeVisible();
    await expect(modal.locator('button[name="confirm"]')).toHaveCount(0);

    const output = modal.getByRole('region', { name: 'Output' });
    await expect(output).toBeHidden();
    await modal.getByText('Show raw composer output').click();
    await expect(output).toBeVisible();
    await expect(output).toHaveCSS('white-space', 'pre-wrap');
    await expect(output).toHaveCSS('font-family', /mono/i);
    expect(await output.innerText()).toMatch(/^First line\n<b>Second<\/b> line\n(text background ?){8}\n(long){100}\n+(\nmore){50}$/);
    await expectNoScrollbar(output);
    await expect(output.getByText('First line')).toHaveCSS('color', 'rgb(126, 231, 135)');
    await expectNoViolations(page, ['typo3-backend-modal .modal-body']);
});

test('A list that fails to load can be loaded again', async ({ backend, page }) => {
    await backend.openPackageManager();
    const frame = backend.contentFrame;
    await page.route(/package-manager\/repositories/, (route) => route.fulfill({
        status: 500,
        contentType: 'application/json',
        body: JSON.stringify({ status: 'error', message: 'composer.json is broken' }),
    }), { times: 1 });
    await frame.getByRole('tab', { name: 'Repositories' }).click();

    await expect(frame.locator('typo3-package-manager').getByRole('alert')).toContainText('composer.json is broken');
    await frame.getByRole('button', { name: 'Try again' }).click();
    await expect(frame.locator('.card-title', { hasText: 'Configured Repositories' })).toBeVisible();
});

test('Buttons of a card are next to its title, or below if there is no space', async ({ backend, page }) => {
    await backend.openPackageManager();
    const frame = backend.contentFrame;
    await frame.getByRole('tab', { name: 'Repositories' }).click();
    const button = frame.getByRole('button', { name: 'Add Credentials' });
    const text = frame.locator('.card-header-body', { hasText: 'Authentication' });
    await expect(button).toBeVisible();

    const positions = async () => ({ button: (await button.boundingBox())!, text: (await text.boundingBox())! });
    const wide = await positions();
    expect(wide.button.y).toBeLessThan(wide.text.y + wide.text.height);
    expect(wide.button.x).toBeGreaterThanOrEqual(wide.text.x + wide.text.width);

    await page.setViewportSize({ width: 340, height: 800 });
    await expect(async () => {
        const narrow = await positions();
        expect(narrow.button.y).toBeGreaterThan(narrow.text.y + narrow.text.height);
    }).toPass({ timeout: 10000 });
});

test('The dependency tree scrolls with the page and keeps its buttons visible', async ({ backend, page }) => {
    await backend.openPackageManager();
    const frame = backend.contentFrame;
    await frame.getByRole('tab', { name: 'Dependency Tree' }).click();
    const tree = frame.getByRole('tree');
    await expect(tree).toBeVisible({ timeout: 60000 });
    await frame.getByRole('button', { name: 'Level 1' }).click();
    const collapse = frame.getByRole('button', { name: 'Collapse', exact: true });

    // Neither the tree nor its card has an own scrollbar.
    expect(await tree.evaluate((element) => [element, element.parentElement!].every((e) => e.scrollHeight <= e.clientHeight))).toBe(true);

    const nodes = tree.getByRole('treeitem');
    await nodes.first().focus();
    await page.keyboard.press('End');
    await expect(nodes.last()).toBeFocused();
    await expect(nodes.last()).toBeInViewport();
    await expect(collapse).toBeInViewport();

    // The focused row is below the sticky header, not behind it.
    const header = frame.locator('.pm-card-header-sticky');
    for (let i = 0; i < 40; i++) {
        await page.keyboard.press('ArrowUp');
    }
    const row = frame.locator('[role="treeitem"]:focus > .pm-tree-row');
    const [rowBox, headerBox] = [(await row.boundingBox())!, (await header.boundingBox())!];
    expect(rowBox.y).toBeGreaterThanOrEqual(headerBox.y + headerBox.height);

    await collapse.click();
    await expect(tree.locator('[aria-expanded="true"]')).toHaveCount(0);
});
