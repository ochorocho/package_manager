import { defineConfig } from '@playwright/test';
import config from './playwright.config';

/**
 * Upgrades the installation of Tests/Upgrade/start.sh, so it can only run once
 * for each start.
 */
export default defineConfig({
    ...config,
    testDir: './Tests/Playwright/upgrade',
    globalSetup: undefined,
    retries: 0,
    timeout: 10 * 60_000,
    use: { ...config.use, actionTimeout: 30_000, baseURL: 'https://web:8099' },
});
