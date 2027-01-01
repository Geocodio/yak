import type { Page } from 'playwright/test';
import { expect, savedPage, test } from '../support/yak.ts';

const line = (page: Page) => page.getByTestId('thread-unread-line');
const card = (page: Page) => page.getByTestId('thread-recap');
const returning = 'thread/families/recap-returning';

/** Counts the props reloads that ask the server for the recap. */
function countRecapAsks(page: Page): () => number {
    let asks = 0;
    page.on('request', (request) => {
        if (request.method() === 'GET' && (request.headers()['x-inertia-partial-data'] ?? '').split(',').includes('recap')) {
            asks++;
        }
    });

    return () => asks;
}

/** The sidebar list says that the open thread is read, so that it asks for no second seen post. */
function openThreadIsRead(yak: import('../support/yak.ts').Yak, name: string): (props: { threadList: { starred: Row[]; needsYou: Row[]; threads: Row[] } | null }) => void {
    const read = (list: { starred: Row[]; needsYou: Row[]; threads: Row[] }) => [...list.starred, ...list.needsYou, ...list.threads].forEach((row) => {
        row.isUnread = false;
    });
    const list = savedPage(name).answers!['/threads/list'];
    read(list);
    yak.answer('GET', '/threads/list', { json: list });

    return (props) => {
        if (props.threadList !== null) {
            read(props.threadList);
        }
    };
}

type Row = { isUnread: boolean };

/** Forces the visibility of the tab the way the browser reports it, and tells the page. */
function setTabVisibility(page: Page, state: 'hidden' | 'visible') {
    return page.evaluate((value) => {
        Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => value });
        document.dispatchEvent(new Event('visibilitychange'));
    }, state);
}

test('shows Priya the line and the card when she comes back', async ({ yak, page }) => {
    await yak.open(returning);

    await expect(line(page)).toContainText('New since you left at');
    await expect(card(page)).toContainText('Since you left');
    await expect(card(page)).toContainText('Jonas asked for “Change something”. Yak: “The Won column is now Closed.”');
    await expect(card(page)).toContainText('commented: “Comment 1 for the team');
    await expect(page.getByTestId('thread-recap-now')).toContainText('Nothing queued. Waiting for the next request.');
    await expect(page.getByTestId('thread-recap-item')).toHaveCount(2);
    expect(await page.getByTestId('thread-recap-item').evaluateAll((rows) => rows.map((row) => (row as HTMLElement).dataset.kind))).toEqual(['request', 'comment']);
});

test('jumps to the first unread item', async ({ yak, page }) => {
    await yak.open('thread/families/recap-many-comments');
    // A long recap scrolls in itself, so its buttons and the message box stay in the window.
    await expect(page.getByTestId('thread-recap-dismiss')).toBeInViewport({ ratio: 0.99 });
    await expect(page.getByTestId('thread-composer-input')).toBeInViewport({ ratio: 0.99 });
    await page.getByTestId('thread-recap-jump').click();

    await expect.poll(() => page.evaluate(() => {
        const unread = document.querySelector('[data-testid="thread-unread-line"]')!.getBoundingClientRect();
        const box = document.querySelector('[data-testid="thread-conversation-scroller"]')!.getBoundingClientRect();

        return unread.top >= box.top && unread.bottom <= box.bottom;
    })).toBe(true);
});

for (const height of [669, 600]) {
    test(`keeps a row and its buttons in view beside a stop card in a window ${height} px high`, async ({ yak, page }) => {
        await page.setViewportSize({ width: 951, height });
        await yak.open('thread/families/recap-many-comments');

        await expect(page.getByTestId('thread-recap-jump')).toBeInViewport({ ratio: 0.99 });
        await expect(page.getByTestId('thread-recap-dismiss')).toBeInViewport({ ratio: 0.99 });
        await expect(page.getByTestId('thread-recap-item').first()).toBeInViewport({ ratio: 0.99 });
        // The message box rests as one line; Send comes with the focus.
        await page.getByTestId('thread-composer-input').click();
        await expect(page.getByTestId('thread-send')).toBeInViewport({ ratio: 0.99 });
    });
}

test('gives way to a stop card, which keeps its buttons in view', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1280, height: 720 });
    await yak.open('thread/families/recap-many-comments');

    await expect(page.getByTestId('stop-retry')).toBeInViewport({ ratio: 0.99 });
    await expect(page.getByTestId('stop-show-log')).toBeInViewport({ ratio: 0.99 });
    await expect(page.getByTestId('thread-recap-dismiss')).toBeInViewport({ ratio: 0.99 });
    await expect(page.getByTestId('thread-recap-item').first()).toBeInViewport({ ratio: 0.99 });
});

test('keeps the card and the line through a reload of the props, hides the card on Dismiss, and opens no card when a comment arrives while Priya reads', async ({ yak, page }) => {
    await yak.open(returning);
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

    // The server has seen the thread by now, so its next props carry no recap. A thread event makes the page reload them.
    yak.props.recap = null;
    const reloads = yak.sentTo('GET', '/threads/thread01').length;
    // A thread event changes the live props signature; an entry alone reloads nothing.
    yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'recap-reload' });
    await expect.poll(() => yak.sentTo('GET', '/threads/thread01').length).toBeGreaterThan(reloads);
    await expect(card(page)).toBeVisible();
    await expect(line(page)).toBeVisible();

    await page.getByTestId('thread-recap-dismiss').click();
    await expect(card(page)).toHaveCount(0);
    await expect(line(page)).toBeVisible();
});

test('opens no card when a recap arrives in the props of a visit that had none', async ({ yak, page }) => {
    await yak.open(returning, (props) => {
        props.recap = null;
    });
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    await expect(page.getByTestId('thread-conversation-scroller')).toBeVisible();

    yak.props.recap = savedPage(returning).props.recap;
    const reloads = yak.sentTo('GET', '/threads/thread01').length;
    // A thread event changes the live props signature; an entry alone reloads nothing.
    yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'recap-reload' });
    await expect.poll(() => yak.sentTo('GET', '/threads/thread01').length).toBeGreaterThan(reloads);

    await expect(card(page)).toHaveCount(0);
});

test('catches Elena up on her first visit', async ({ yak, page }) => {
    await yak.open('thread/families/recap-first-visit');

    await expect(card(page)).toContainText('Catch up, Elena');
    await expect(card(page)).toContainText('Only you see this');
    await expect(line(page)).toHaveCount(0);
    await expect(page.getByTestId('thread-recap-jump')).toHaveCount(0);
    await expect(page.getByTestId('thread-recap-dismiss')).toBeVisible();
});

test('shows the live queue row', async ({ yak, page }) => {
    await yak.open('thread/families/recap-paused');

    await expect(page.getByTestId('thread-recap-now')).toContainText('Paused by Priya. 1 request waiting.');
});

test('shows nothing new to a person alone', async ({ yak, page }) => {
    await yak.open('thread/families/recap-alone');

    await expect(page.getByTestId('thread-conversation-scroller')).toBeVisible();
    await expect(line(page)).toHaveCount(0);
    await expect(card(page)).toHaveCount(0);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('shows the card and the line, and the card goes away on Dismiss', async ({ yak, page }) => {
        await yak.open(returning);

        await expect(card(page)).toBeVisible();
        await expect(line(page)).toBeVisible();
        await page.getByTestId('thread-recap-dismiss').click();
        await expect(card(page)).toHaveCount(0);
    });
});

test.describe('the position that the page stores', () => {
    const seen = '/threads/thread01/seen';

    test('posts it when the thread opens and when Priya leaves, and nothing while she scrolls', async ({ yak, page }) => {
        await yak.open('thread/families/recap-alone', openThreadIsRead(yak, 'thread/families/recap-alone'));
        await yak.waitForSent('POST', seen, 1);

        for (let round = 0; round < 10; round++) {
            await page.getByTestId('thread-conversation-scroller').evaluate((scroller, round) => {
                scroller.scrollTop = round % 2 === 0 ? 0 : scroller.scrollHeight;
            }, round);
        }
        expect(yak.sentTo('POST', seen)).toHaveLength(1);

        await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide')));
        await yak.waitForSent('POST', seen, 2);
    });

    test('posts it when the tab hides, and nothing more when a hidden tab closes', async ({ yak, page }) => {
        await yak.open('thread/families/recap-alone', openThreadIsRead(yak, 'thread/families/recap-alone'));
        await yak.waitForSent('POST', seen, 1);

        await setTabVisibility(page, 'hidden');
        await yak.waitForSent('POST', seen, 2);
        await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide')));
        await page.clock.fastForward(1000);
        expect(yak.sentTo('POST', seen)).toHaveLength(2);
    });

    test('asks for the recap when she comes back to a tab hidden while others worked', async ({ yak, page }) => {
        const recap = savedPage(returning).props.recap;
        const read = openThreadIsRead(yak, returning);
        await yak.open(returning, (props) => {
            read(props);
            props.recap = null;
        });
        await yak.waitForSent('POST', seen, 1);
        await expect(card(page)).toHaveCount(0);

        await setTabVisibility(page, 'hidden');
        await yak.waitForSent('POST', seen, 2);
        yak.props.recap = recap;
        const asks = countRecapAsks(page);
        await setTabVisibility(page, 'visible');

        await expect(card(page)).toContainText('Since you left');
        await expect(line(page)).toBeVisible();
        expect(asks()).toBe(1);
    });

    test('sends no extra request when she comes back to a thread she works in alone', async ({ yak, page }) => {
        await yak.open('thread/families/recap-alone', openThreadIsRead(yak, 'thread/families/recap-alone'));
        await yak.waitForSent('POST', seen, 1);
        const asks = countRecapAsks(page);

        await setTabVisibility(page, 'hidden');
        await setTabVisibility(page, 'visible');
        await page.clock.fastForward(8000);

        expect(asks()).toBe(0);
    });

    test('tries the recap again, without a toast, when the request on her return fails', async ({ yak, page }) => {
        const recap = savedPage(returning).props.recap;
        const read = openThreadIsRead(yak, returning);
        await yak.open(returning, (props) => {
            read(props);
            props.recap = null;
        });
        await yak.waitForSent('POST', seen, 1);

        await setTabVisibility(page, 'hidden');
        await yak.waitForSent('POST', seen, 2);
        yak.props.recap = recap;
        let failures = 0;
        await page.route('**/threads/thread01', async (route) => {
            if (route.request().headers()['x-inertia-partial-data']?.includes('recap') && failures === 0) {
                failures++;
                await route.fulfill({ status: 500, json: {} });

                return;
            }
            await route.fallback();
        });
        await setTabVisibility(page, 'visible');
        await expect.poll(() => failures).toBe(1);

        await expect(card(page)).toHaveCount(0);
        expect(yak.sentTo('POST', seen)).toHaveLength(2);
        await page.clock.fastForward(5000);

        await expect(card(page)).toContainText('Since you left');
        await expect(page.getByText('Could not reach the server')).toHaveCount(0);
    });
});
