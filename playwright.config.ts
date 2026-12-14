import { defineConfig } from 'playwright/test';

/**
 * Page tests: the real bundle in a real browser, with saved answers in place of the server. See "Test Patterns" in CLAUDE.md.
 */
export default defineConfig({
    testDir: './tests/Pages',
    outputDir: './tests/Pages/results',
    fullyParallel: true,
    forbidOnly: Boolean(process.env.CI),
    reporter: process.env.CI ? [['list'], ['github']] : 'dot',
    timeout: 15_000,
    expect: { timeout: 5_000 },
    use: {
        baseURL: 'http://yak.test',
        viewport: { width: 1280, height: 720 },
        locale: 'en-US',
        timezoneId: 'UTC',
        serviceWorkers: 'block',
        trace: 'retain-on-failure',
        testIdAttribute: 'data-testid',
    },
});
