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

    test('measure the page again after the keyboard left it too short, and not after a fold', async ({ yak, page }) => {
        await insideApp(page);
        // Unfolded and upright. Folding keeps the direction, so only the new width says that the lower height is right.
        await page.setViewportSize({ width: 669, height: 902 });
        await yak.open('thread/phone/running');
        // The repair hides the page for one measurement, which leaves a style attribute on its root.
        const repairs = await page.evaluateHandle(() => {
            const seen = { count: 0 };
            new MutationObserver(() => (seen.count += 1)).observe(document.getElementById('app') as HTMLElement, { attributes: true, attributeFilter: ['style'] });

            return seen;
        });
        const input = page.getByTestId('thread-composer-input');
        const typeAndLeave = async (): Promise<number> => {
            await input.focus();
            await input.blur();
            await page.clock.runFor(1000);

            return repairs.evaluate(({ count }) => count);
        };

        await page.setViewportSize({ width: 466, height: 678 });
        await expect.poll(() => page.evaluate(() => window.innerHeight)).toBe(678);
        expect(await typeAndLeave()).toBe(0);

        await page.setViewportSize({ width: 466, height: 600 });
        await expect.poll(() => page.evaluate(() => window.innerHeight)).toBe(600);
        expect(await typeAndLeave()).toBeGreaterThan(0);
    });

    test('show none of it in a browser', async ({ yak, page }) => {
        await yak.open('observations/index');
        await page.getByTestId('mobile-nav-trigger').click();
        await expect(page.getByTestId('mobile-nav')).toBeVisible();
        await expect(page.getByTestId('mobile-nav-app-settings')).toHaveCount(0);
    });
});
