import { expect, test, type Yak } from '../support/yak.ts';
import { appOrigin, previewTab, serveFrames } from './helpers.ts';
import type { Page } from 'playwright/test';

/** The Preview tab with the running app and notes on it. */
const openApp = (yak: Yak) => yak.open('thread/files/preview', undefined, previewTab);
const trouble = (page: Page) => page.getByTestId('preview-trouble');
const notesTag = '<script src="/yak-notes.js" data-yak-parent="http://yak.test"></script>';
/** An app whose own script is gone, as after a build that replaced it. */
const emptyApp = `<html><head>${notesTag}</head><body><div id="app"></div><script src="/assets/app.js"></script></body></html>`;

/** The Mac app's side of the bridge; `__fail` reports a frame that did not load. */
const fakeBridge = () => {
    Object.assign(globalThis, {
        yakDesktop: {
            version: '1.0.0',
            setTabStatus: () => {},
            restartToUpdate: () => {},
            onUpdateReady: () => () => {},
            onPreviewFrameFailed: (callback: unknown) => {
                Object.assign(globalThis, { __fail: callback });

                return () => {};
            },
        },
    });
};
const fail = (page: Page, failure: { url: string; code: number; reason: string }) => page.evaluate((value) => (globalThis as unknown as { __fail: (failure: unknown) => void }).__fail(value), failure);

test('says why an app shows an empty page, and asks Yak to fix it with the first error', async ({ yak, page }) => {
    serveFrames(yak, { app: emptyApp });
    await openApp(yak);
    await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();
    await expect(trouble(page)).toHaveCount(0);

    await page.clock.fastForward(5000);

    await expect(trouble(page)).toContainText('The app shows an empty page');
    await expect(page.getByTestId('preview-trouble-error')).toContainText(`Could not load the script ${appOrigin}/assets/app.js`);
    await expect(page.getByTestId('app-notes-unavailable')).toHaveCount(0);
    await page.getByTestId('preview-trouble-ask').click();
    const sent = await yak.waitForSent('POST', '/threads/thread01/messages');
    expect(sent.body.message).toContain('The preview shows an empty page at /');
    expect(sent.body.message).toContain(`Could not load the script ${appOrigin}/assets/app.js`);
});

test('an empty page can be shown anyway', async ({ yak, page }) => {
    serveFrames(yak, { app: emptyApp });
    await openApp(yak);
    await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();
    await page.clock.fastForward(5000);

    await page.getByTestId('preview-trouble-dismiss').click();

    await expect(trouble(page)).toHaveCount(0);
});

test('a page with something on it gets no card', async ({ yak, page }) => {
    serveFrames(yak);
    await openApp(yak);
    await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();

    await page.clock.fastForward(20000);

    await expect(page.getByTestId('output-stage')).toBeVisible();
    await expect(trouble(page)).toHaveCount(0);
});

test('says that it waits while the app is slow to answer', async ({ yak, page }) => {
    serveFrames(yak);
    let answer: () => void = () => undefined;
    const answered = new Promise<void>((resolve) => (answer = resolve));
    await page.route(`${appOrigin}/`, async (route) => {
        await answered;
        await route.fallback();
    });
    await openApp(yak);
    await expect(page.getByTestId('preview-loading')).toBeVisible();

    await page.clock.fastForward(10000);
    await expect(trouble(page)).toContainText('Waiting for the app to answer');

    answer();
    await expect(trouble(page)).toHaveCount(0);
});

test('the retry page of the proxy speaks for itself, without the line about notes', async ({ yak, page }) => {
    serveFrames(yak, { app: `<body>The app is not answering right now<script>parent.postMessage({ type: 'yak.preview.unreachable' }, '*');</script></body>` });
    await openApp(yak);
    await expect(page.frameLocator('[data-testid="output-frame"]').getByText('The app is not answering right now')).toBeVisible();
    await expect(page.getByTestId('preview-loading')).toHaveCount(0);

    await page.clock.fastForward(6000);

    await expect(page.getByTestId('preview-panel')).toBeVisible();
    await expect(page.getByTestId('app-notes-unavailable')).toHaveCount(0);
    await expect(trouble(page)).toHaveCount(0);
});

test.describe('in the Mac app', () => {
    test.beforeEach(async ({ yak, page }) => {
        await page.addInitScript(fakeBridge);
        serveFrames(yak);
        await openApp(yak);
        await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();
    });

    test('names the site that refuses to be framed, until a reload', async ({ page }) => {
        await fail(page, { url: 'https://accounts.example.com/login', code: -27, reason: 'ERR_BLOCKED_BY_RESPONSE' });
        await expect(trouble(page)).toContainText('accounts.example.com does not allow this');
        await expect(page.getByTestId('preview-trouble-open')).toHaveText('Open in a Yak tab');

        await page.getByTestId('preview-trouble-reload').click();

        await expect(trouble(page)).toHaveCount(0);
        await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();
    });

    test('shows the error of a page that could not load', async ({ page }) => {
        await fail(page, { url: `${appOrigin}/`, code: -101, reason: 'ERR_CONNECTION_RESET' });

        await expect(trouble(page)).toContainText('The preview could not load');
        await expect(page.getByTestId('preview-trouble-error')).toHaveText('ERR_CONNECTION_RESET');
    });
});
