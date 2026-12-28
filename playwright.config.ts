import { defineConfig, devices } from '@playwright/test';

/**
 * Playwright config for the Package Manager extension.
 *
 * Runs against the DDEV project it is started in, https://pm.ddev.site by default.
 * Tests live in Tests/Playwright/e2e and use the local backend fixture
 * defined in Tests/Playwright/fixtures/setup-fixtures.ts.
 */
export default defineConfig({
    testDir: './Tests/Playwright/e2e',
    globalSetup: './Tests/Playwright/global-setup.ts',
    fullyParallel: false,
    forbidOnly: !!process.env.CI,
    retries: process.env.CI ? 2 : 1,
    workers: 1,
    // Every test logs in and may wait for Composer.
    timeout: 90_000,
    reporter: [['list'], ['html', { open: 'never' }]],
    use: {
        baseURL: process.env.PLAYWRIGHT_BASE_URL ?? `https://${process.env.DDEV_SITENAME ?? 'pm'}.ddev.site`,
        ignoreHTTPSErrors: true,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'retain-on-failure',
    },
    projects: [
        {
            name: 'chromium',
            use: { ...devices['Desktop Chrome'] },
        },
    ],
});
