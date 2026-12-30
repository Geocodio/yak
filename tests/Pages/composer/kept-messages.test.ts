import type { FrameLocator, Page } from 'playwright/test';
import { connect, expect, test, type Yak } from '../support/yak.ts';
import { keptIn } from './helpers.ts';

/* Unsent messages that outlive their page. Browsers have locks at a secure address only, so the fake address counts as one here; the light headless browser ignores that, the full one does not. */
test.use({ channel: 'chromium', launchOptions: { args: ['--unsafely-treat-insecure-origin-as-secure=http://yak.test'] } });
test.skip(({ browserName }) => browserName !== 'chromium', 'Only Chromium can treat the fake address as secure.');

const messages = '/threads/thread01/messages';
const refusal = { status: 403, json: { message: 'This thread is closed.' } };
const noAnswer = () => new Promise<undefined>(() => {});

async function send(view: Page | FrameLocator, text = 'Hello'): Promise<void> {
    await view.getByTestId('thread-composer-input').fill(text);
    await view.getByTestId('thread-send').click();
}

test.describe('a sub-thread in the frame beside its parent', () => {
    const childMessages = '/threads/thread02/messages';

    async function openFrame(yak: Yak, page: Page): Promise<FrameLocator> {
        await page.setViewportSize({ width: 1440, height: 900 });
        yak.serve('thread/phone/frame');
        await yak.open('thread/phone/parent', undefined, '/threads/thread01#panel=thread:thread02');

        return page.frameLocator('[data-testid="sub-thread-frame"]');
    }

    test('shows its refused message again after a reload', async ({ yak, page }) => {
        const frame = await openFrame(yak, page);
        yak.answer('POST', childMessages, refusal);
        await send(frame);
        await expect(frame.getByTestId('thread-message-unsent-status')).toContainText('This thread is closed.');

        await page.reload();
        await expect(frame.getByTestId('thread-message-unsent')).toContainText('Hello');
        expect(yak.sentTo('POST', childMessages)).toHaveLength(1);
    });

    test('shows why its message was refused when another page sent it', async ({ yak, page }) => {
        const frame = await openFrame(yak, page);
        yak.answer('POST', childMessages, noAnswer);
        await send(frame);
        await yak.waitForSent('POST', childMessages);

        let refuse = (): void => {};
        const held = new Promise<void>((resolve) => {
            refuse = resolve;
        });
        yak.answer('POST', childMessages, async () => {
            await held;

            return refusal;
        });
        await page.reload();
        await yak.waitForSent('POST', childMessages, 2);
        await expect(frame.getByTestId('thread-composer-input')).toBeVisible();
        refuse();
        await expect(frame.getByTestId('thread-message-unsent-status')).toContainText('This thread is closed.');
        expect(yak.sentTo('POST', childMessages)).toHaveLength(2);
    });
});

test('an ended session does not make two open tabs pass a message back and forth', async ({ yak, page, context, live }) => {
    await yak.open('thread/composer/waiting');
    yak.answer('POST', messages, noAnswer);
    await send(page);
    await yak.waitForSent('POST', messages);

    const tab = await connect(context, live);
    await tab.open('home/start');
    for (const each of [yak, tab]) {
        each.answer('POST', messages, { status: 401, json: { message: 'Unauthenticated.' } });
    }
    await yak.open('home/start');
    await yak.waitForSent('POST', messages, 2);
    await expect.poll(() => keptIn(page)).toEqual(['Hello']);
    // A page takes messages over one at a time, so once this turn comes the other tab is done with its own.
    await page.evaluate(() => new BroadcastChannel('yak-outbox').postMessage({ type: 'left' }));
    await tab.page.evaluate(() => navigator.locks.request('yak-outbox', () => undefined));

    expect(tab.sentTo('POST', messages)).toHaveLength(0);
    expect(await keptIn(page)).toEqual(['Hello']);
});

test('log out in one tab makes the other tabs forget their messages', async ({ yak, page, context, live }) => {
    await yak.open('thread/composer/waiting');
    let refuse = (): void => {};
    const held = new Promise<void>((resolve) => {
        refuse = resolve;
    });
    yak.answer('POST', messages, async () => {
        await held;

        return refusal;
    });
    await send(page);
    await expect.poll(() => keptIn(page)).toEqual(['Hello']);

    const tab = await connect(context, live);
    await tab.open('home/start');
    await tab.page.getByTestId('rail-user').click();
    await tab.page.getByRole('menuitem', { name: 'Log out' }).click();
    await expect(page.getByTestId('thread-message-unsent')).toHaveCount(0);
    refuse();
    await send(page, 'After the log out');
    await expect(page.getByTestId('thread-message-unsent-status')).toContainText('This thread is closed.');
    expect(await keptIn(page)).toEqual([]);
});

test('a log out that does not reach the server keeps the messages, and the page still keeps new ones', async ({ yak, page }) => {
    await yak.open('thread/composer/waiting');
    yak.answer('POST', messages, { status: 503 });
    yak.answer('POST', '/logout', { status: 503 });
    await send(page);
    await expect.poll(() => keptIn(page)).toEqual(['Hello']);
    await page.getByTestId('rail-user').click();
    await page.getByRole('menuitem', { name: 'Log out' }).click();

    await expect(page.getByText('Could not log you out.').first()).toBeVisible();
    await expect(page.getByTestId('thread-message-unsent')).toContainText('Hello');
    await send(page, 'Another one');
    await expect.poll(() => keptIn(page)).toEqual(['Hello', 'Another one']);
});

test('a log out that gets no answer shows its progress, and says after a while that it failed', async ({ yak, page }) => {
    // The clock of the test moves timers only, so the time limit of a request runs on one here.
    await page.addInitScript(() => {
        AbortSignal.timeout = (milliseconds) => {
            const controller = new AbortController();
            setTimeout(() => controller.abort(new DOMException('Timed out', 'TimeoutError')), milliseconds);

            return controller.signal;
        };
    });
    // This page has no background reload, which would also remove the bar.
    await yak.open('changelog');
    yak.answer('POST', '/logout', noAnswer);
    await page.getByTestId('rail-user').click();
    await page.getByRole('menuitem', { name: 'Log out' }).click();
    await expect(page.locator('#nprogress .bar')).toBeVisible();

    await yak.waitForSent('POST', '/logout');
    await page.clock.fastForward(31_000);
    await expect(page.getByText('Could not log you out.').first()).toBeVisible();
    await expect(page.locator('#nprogress')).toHaveCount(0);
});

test('a second tab leaves a message to the tab that sends it, and takes it once that tab is closed', async ({ yak, page, context, live }) => {
    await yak.open('thread/composer/waiting');
    yak.answer('POST', messages, noAnswer);
    await send(page);
    const first = await yak.waitForSent('POST', messages);

    const second = await connect(context, live);
    await second.open('home/start');
    // A page takes messages over one at a time, so once this turn comes the tab is done with its own.
    await second.page.evaluate(() => navigator.locks.request('yak-outbox', () => undefined));
    expect(second.sentTo('POST', messages)).toHaveLength(0);

    await page.close();
    const third = await connect(context, live);
    await third.open('home/start');
    expect((await third.waitForSent('POST', messages)).body).toEqual(first.body);
    expect(second.sentTo('POST', messages)).toHaveLength(0);
});

test.describe('a message that is refused while the person is on another page', () => {
    /** Sends from the thread, goes to the start page without a page load, and gives the answer that `answer` holds back. */
    async function leaveWhileSending(yak: Yak, page: Page, answer: { status: number; json: { message: string } }): Promise<() => void> {
        let release = (): void => {};
        const held = new Promise<void>((resolve) => {
            release = resolve;
        });
        yak.serve('home/start');
        await yak.open('thread/composer/waiting');
        yak.answer('POST', messages, async () => {
            await held;

            return answer;
        });
        await send(page);
        await yak.waitForSent('POST', messages);
        await page.getByTestId('thread-view-close').click();
        await expect(page.getByTestId('thread-composer')).toHaveCount(0);

        return release;
    }

    test('is still there when the browser cannot store it', async ({ yak, page }) => {
        await page.addInitScript(() => {
            IDBObjectStore.prototype.put = () => {
                throw new DOMException('Full', 'QuotaExceededError');
            };
        });
        const release = await leaveWhileSending(yak, page, refusal);
        const answered = page.waitForResponse((response) => response.url().endsWith(messages));
        release();
        await answered;
        // The failed write is over once a later change of the same store is.
        await keptIn(page);
        await page.goBack();
        await expect(page.getByTestId('thread-message-unsent')).toContainText('Hello');
        await expect(page.getByTestId('thread-message-unsent-status')).toContainText('This thread is closed.');
    });

    test('stays with its page when only the session had ended', async ({ yak, page }) => {
        const release = await leaveWhileSending(yak, page, { status: 401, json: { message: 'Unauthenticated.' } });
        const answered = page.waitForResponse((response) => response.url().endsWith(messages));
        release();
        await answered;
        await keptIn(page);
        await page.goBack();
        await expect(page.getByTestId('thread-message-unsent-status')).toContainText('Your session expired.');
        expect(yak.sentTo('POST', messages)).toHaveLength(1);
    });

    test('shows once when the person comes back to the thread', async ({ yak, page }) => {
        const release = await leaveWhileSending(yak, page, refusal);
        release();
        await page.goBack();
        await expect(page.getByTestId('thread-message-unsent-status')).toContainText('This thread is closed.');
        await expect(page.getByTestId('thread-message-unsent')).toHaveCount(1);
        await expect.poll(() => keptIn(page)).toEqual(['Hello']);
    });
});

test('a page that was already open does not send what a closed page left', async ({ yak, page, context, live }) => {
    const open = await connect(context, live);
    await open.open('thread/composer/waiting');
    await expect(open.page.getByTestId('thread-composer-input')).toBeVisible();

    await yak.open('thread/composer/waiting');
    yak.answer('POST', messages, noAnswer);
    await send(page);
    await yak.waitForSent('POST', messages);
    await expect.poll(() => keptIn(page)).toEqual(['Hello']);
    await page.close();

    // Another page asks the open one to look at what is kept.
    const other = await context.newPage();
    await other.route('**/*', (route) => route.fulfill({ contentType: 'text/html', body: '' }));
    await other.goto('http://yak.test/empty');
    await other.evaluate(() => new BroadcastChannel('yak-outbox').postMessage({ type: 'left' }));
    await open.page.evaluate(() => navigator.locks.request('yak-outbox', () => undefined));

    expect(open.sentTo('POST', messages)).toHaveLength(0);
    expect(await keptIn(open.page)).toEqual(['Hello']);
});
