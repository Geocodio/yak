import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

/** The iPhone app adds this handler to its web view; here it keeps what the page sent. */
async function insideApp(page: Page): Promise<() => Promise<unknown>> {
    await page.addInitScript(() => {
        const sent: unknown[] = [];
        Object.assign(window, { webkit: { messageHandlers: { yakApp: { postMessage: (message: unknown) => sent.push(message) } } }, sentToApp: sent });
    });

    return () => page.evaluate(() => (window as unknown as { sentToApp: unknown[] }).sentToApp);
}

test.describe('the pages in the iPhone app', () => {
    test.use({ viewport: { width: 466, height: 678 }, isMobile: true, hasTouch: true, userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 27_1 like Mac OS X) AppleWebKit/605.1.15 YakApp/2.0' });

    test('open the settings of the app from the navigation', async ({ yak, page }) => {
        const sentToApp = await insideApp(page);
        await yak.open('observations/index');
        await page.getByTestId('mobile-nav-trigger').click();
        await page.getByTestId('mobile-nav-app-settings').click();
        expect(await sentToApp()).toEqual([{ type: 'openSettings' }]);
        await expect(page.getByTestId('mobile-nav')).toBeHidden();
    });

    test('open the settings of the app from the menu of the person on a wide screen', async ({ yak, page }) => {
        const sentToApp = await insideApp(page);
        await page.setViewportSize({ width: 951, height: 620 });
        await yak.open('observations/index', (props) => {
            props.isDesktopSession = true;
        });
        await page.getByTestId('rail-user').click();
        await expect(page.getByRole('menuitem', { name: 'Log out' })).toHaveCount(0);
        await page.getByTestId('rail-app-settings').click();
        expect(await sentToApp()).toEqual([{ type: 'openSettings' }]);
    });

    test('leave push to the app, and offer nothing to install', async ({ yak, page }) => {
        const sentToApp = await insideApp(page);
        await yak.open('settings/notifications');
        await expect(page.getByTestId('gate-app')).toBeVisible();
        for (const gate of ['gate-ios', 'gate-off', 'gate-unconfigured']) {
            await expect(page.getByTestId(gate)).toHaveCount(0);
        }
        await expect(page.getByText('Install Yak as an app')).toHaveCount(0);
        await page.getByTestId('open-app-settings').click();
        expect(await sentToApp()).toEqual([{ type: 'openSettings' }]);
    });

    test('show none of it in a browser', async ({ yak, page }) => {
        await yak.open('observations/index');
        await page.getByTestId('mobile-nav-trigger').click();
        await expect(page.getByTestId('mobile-nav')).toBeVisible();
        await expect(page.getByTestId('mobile-nav-app-settings')).toHaveCount(0);
    });
});
