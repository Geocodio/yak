import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { expect, test, type Yak } from '../support/yak.ts';
import { appHtml, appOrigin, frameOf, previewTab, serveFrames } from './helpers.ts';
import type { Page } from 'playwright/test';

/** The Preview tab with the running app and notes on it. */
const openApp = (yak: Yak) => yak.open('thread/files/preview', undefined, previewTab);
const trouble = (page: Page) => page.getByTestId('preview-trouble');
const notesTag = '<script src="/yak-notes.js" data-yak-parent="http://yak.test"></script>';
/** An app whose own script is gone, as after a build that replaced it. */
const emptyApp = `<html><head>${notesTag}</head><body><div id="app"></div><script src="/assets/app.js"></script></body></html>`;

/** The Mac app's side of the bridge; `__fail` reports a frame that did not load, and `__loaded` one that did. */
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
            onPreviewFrameLoaded: (callback: unknown) => {
                Object.assign(globalThis, { __loaded: callback });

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
    expect(sent.body.message).toContain('The preview shows an empty page at `/`');
    expect(sent.body.message).toContain(`Could not load the script ${appOrigin}/assets/app.js`);
});

test('the card leaves when the app draws after all', async ({ yak, page }) => {
    serveFrames(yak, { app: emptyApp });
    await openApp(yak);
    await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();
    await page.clock.fastForward(5000);
    await expect(trouble(page)).toBeVisible();

    await frameOf(page).locator('#app').evaluate((element) => (element.textContent = 'Deals'));
    await page.clock.fastForward(1000);

    await expect(trouble(page)).toHaveCount(0);
});

test('names the page that a click in the app led to', async ({ yak, page }) => {
    serveFrames(yak, { app: `<html><head>${notesTag}</head><body><a href="/deals">Deals</a></body></html>` });
    yak.answer('GET', `${appOrigin}/deals`, { body: emptyApp, contentType: 'text/html' });
    await openApp(yak);
    await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();
    const link = frameOf(page).getByRole('link', { name: 'Deals' });
    await link.click();
    await expect(link).toHaveCount(0);

    await expect(async () => {
        await page.clock.fastForward(5000);
        await expect(trouble(page)).toContainText('The app shows an empty page', { timeout: 500 });
    }).toPass();
    await expect(trouble(page)).toContainText('The page /deals loaded');
    await page.getByTestId('preview-trouble-ask').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/messages');
    expect(sent.body.message).toContain('The preview shows an empty page at `/deals`.');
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

test('the card of a slow page can be dismissed, and stays away', async ({ yak, page }) => {
    serveFrames(yak);
    await page.route(`${appOrigin}/`, () => undefined);
    await openApp(yak);
    await expect(page.getByTestId('preview-loading')).toBeVisible();
    await page.clock.fastForward(10000);

    await page.getByTestId('preview-trouble-dismiss').click();
    await expect(trouble(page)).toHaveCount(0);

    await page.clock.fastForward(20000);
    await expect(page.getByTestId('preview-loading')).toBeVisible();
    await expect(trouble(page)).toHaveCount(0);
});

/** The page that the proxy itself sends while the app does not answer, taken from the proxy's configuration. */
const retryPage = readFileSync(join(import.meta.dirname, '../../../ansible/roles/ssl/templates/thread-preview.caddy.j2'), 'utf8')
    .split('respond <<HTML\n')[1]
    .split(' HTML {err.status_code}')[0]
    .replaceAll('https://{{ yak_domain }}', 'http://yak.test');

/** The app is down until `start`: every request gets the retry page of the proxy. Returns how many requests got it. */
async function appThatIsDown(page: Page): Promise<{ start: () => void; requests: () => number }> {
    let isDown = true;
    let requests = 0;
    await page.route(`${appOrigin}/`, async (route) => {
        if (!isDown) {
            return route.fallback();
        }
        requests++;

        return route.fulfill({ status: 502, headers: { 'X-Yak-Preview': 'unreachable', 'Content-Type': 'text/html; charset=utf-8' }, body: retryPage });
    });

    return { start: () => (isDown = false), requests: () => requests };
}

test('the retry page of the proxy tries again until the app answers, and then shows it', async ({ yak, page }) => {
    serveFrames(yak);
    const app = await appThatIsDown(page);
    await openApp(yak);
    const waiting = frameOf(page).getByText('The app is not answering right now');
    await expect(waiting).toBeVisible();
    await expect(page.getByTestId('preview-loading')).toHaveCount(0);

    // Each try starts the next one's timer only after its answer.
    for (const count of [2, 3, 4]) {
        await expect(async () => {
            await page.clock.fastForward(2000);
            expect(app.requests()).toBeGreaterThanOrEqual(count);
        }).toPass();
    }
    await expect(waiting).toBeVisible();
    await expect(page.getByTestId('app-notes-unavailable')).toHaveCount(0);
    await expect(trouble(page)).toHaveCount(0);

    app.start();
    await expect(async () => {
        await page.clock.fastForward(2000);
        await expect(waiting).toHaveCount(0, { timeout: 500 });
    }).toPass();
    await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();
});

test('says that notes are unavailable when the app that comes back has none', async ({ yak, page }) => {
    serveFrames(yak, { app: appHtml(false) });
    const app = await appThatIsDown(page);
    await openApp(yak);
    const waiting = frameOf(page).getByText('The app is not answering right now');
    await expect(waiting).toBeVisible();
    await page.clock.fastForward(6000);
    await expect(page.getByTestId('app-notes-unavailable')).toHaveCount(0);

    app.start();
    await expect(async () => {
        await page.clock.fastForward(2000);
        await expect(waiting).toHaveCount(0, { timeout: 500 });
    }).toPass();
    await expect(async () => {
        await page.clock.fastForward(5000);
        await expect(page.getByTestId('app-notes-unavailable')).toBeVisible({ timeout: 500 });
    }).toPass();
});

test('the frame has the name by which the Mac app finds it, with and without notes', async ({ yak, page }) => {
    serveFrames(yak);
    await openApp(yak);
    await expect(page.getByTestId('output-frame')).toHaveAttribute('name', 'yak-preview');

    await yak.open('thread/files/preview', (props) => void delete (props as { appNotes?: unknown }).appNotes, previewTab);
    await page.reload();
    await expect(page.getByTestId('preview-frame')).toHaveAttribute('name', 'yak-preview');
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

    test('the card leaves when a page starts in the frame after all', async ({ page }) => {
        await fail(page, { url: 'https://accounts.example.com/login', code: -27, reason: 'ERR_BLOCKED_BY_RESPONSE' });
        await expect(trouble(page)).toBeVisible();

        await frameOf(page).locator('body').evaluate(() => location.reload());

        await expect(trouble(page)).toHaveCount(0);
    });

    test('shows the error of a page that could not load', async ({ page }) => {
        await fail(page, { url: `${appOrigin}/`, code: -101, reason: 'ERR_CONNECTION_RESET' });

        await expect(trouble(page)).toContainText('The preview could not load');
        await expect(page.getByTestId('preview-trouble-error')).toHaveText('ERR_CONNECTION_RESET');
    });
});

test('in the Mac app without notes, the card leaves when the app says that a page loaded', async ({ yak, page }) => {
    await page.addInitScript(fakeBridge);
    serveFrames(yak);
    await yak.open('thread/files/preview', (props) => void delete (props as { appNotes?: unknown }).appNotes, previewTab);
    await expect(page.getByTestId('preview-frame')).toBeVisible();
    await expect(page.getByTestId('preview-loading')).toHaveCount(0);
    await fail(page, { url: 'https://accounts.example.com/login', code: -27, reason: 'ERR_BLOCKED_BY_RESPONSE' });
    await expect(trouble(page)).toBeVisible();

    await page.evaluate(() => (globalThis as unknown as { __loaded: () => void }).__loaded());

    await expect(trouble(page)).toHaveCount(0);
});
