import { expect, test } from '../support/yak.ts';

const safariOnMac = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';
const withMacApp = (props: { hasMacApp?: true }): void => {
    props.hasMacApp = true;
};

test.describe('a browser on a Mac of a person with the Mac app', () => {
    test.use({ userAgent: safariOnMac });

    test('asks once, and Stay in browser is remembered', async ({ yak, page }) => {
        await yak.open('shell/devices', withMacApp);

        await expect(page.getByTestId('open-in-mac-app-ask')).toBeVisible();
        await page.getByTestId('open-in-mac-app-stay').click();
        await expect(page.getByTestId('open-in-mac-app-ask')).toHaveCount(0);
        expect(await page.evaluate(() => localStorage.getItem('yak:open-in-mac-app'))).toBe('browser');

        await yak.open('shell/devices', withMacApp);
        await expect(page.getByTestId('app-shell')).toBeVisible();
        await expect(page.getByTestId('open-in-mac-app-ask')).toHaveCount(0);
    });

    test('Open in app hands the page over and leaves a page to continue in the browser', async ({ yak, page }) => {
        await yak.open('shell/devices', withMacApp);
        await page.getByTestId('open-in-mac-app-open').click();

        await expect(page.getByTestId('open-in-mac-app-opened')).toBeVisible();
        expect(await page.evaluate(() => localStorage.getItem('yak:open-in-mac-app'))).toBe('app');

        await page.getByTestId('open-in-mac-app-continue').click();
        await expect(page.getByTestId('open-in-mac-app-opened')).toHaveCount(0);
        await expect(page.getByTestId('app-shell')).toBeVisible();
    });

    test('after Open in app, the next page that arrives goes straight to the app', async ({ yak, page }) => {
        await page.addInitScript(() => localStorage.setItem('yak:open-in-mac-app', 'app'));
        await yak.open('shell/devices', withMacApp);

        await expect(page.getByTestId('open-in-mac-app-opened')).toBeVisible();
        await page.getByTestId('open-in-mac-app-always-browser').click();
        await expect(page.getByTestId('open-in-mac-app-opened')).toHaveCount(0);
        expect(await page.evaluate(() => localStorage.getItem('yak:open-in-mac-app'))).toBe('browser');
    });

    test('without the Mac app there is no offer', async ({ yak, page }) => {
        await yak.open('shell/devices');

        await expect(page.getByTestId('app-shell')).toBeVisible();
        await expect(page.getByTestId('open-in-mac-app-ask')).toHaveCount(0);
    });
});

test.describe('the Mac app window', () => {
    test.use({ userAgent: `${safariOnMac} YakDesktop/0.1.1` });

    test('never offers itself', async ({ yak, page }) => {
        await yak.open('shell/devices', withMacApp);

        await expect(page.getByTestId('app-shell')).toBeVisible();
        await expect(page.getByTestId('open-in-mac-app-ask')).toHaveCount(0);
    });
});
