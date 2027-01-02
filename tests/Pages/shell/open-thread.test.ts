import type { Locator, Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';
import { pickThreadView } from './helpers.ts';

const ADDRESS = '/threads/unread01';

/**
 * The new thread page with a list, and a thread in that list that the server answers when the test lets it. As the real
 * server does, it leaves the sidebar out for a browser that says that it has it.
 */
async function openList(yak: Yak, page: Page, change?: (props: Yak['props']) => void, listTab = 'mine') {
    const saved = savedPage('thread/conversation/long');
    await yak.open('threads/new', change, undefined, (list) => Object.assign(list, { version: saved.version }));
    const { starred, needsYou, needsOwner, threads } = yak.props.threadList;
    const { title } = [...starred, ...needsYou, ...(needsOwner ?? []), ...threads].find((row: { id: string }) => row.id === 'unread01') as { title: string };
    const { threadList, nav } = yak.props;
    const thread = { ...saved.props.thread, id: 'unread01', title };
    const answer = (_: unknown, headers: Record<string, string>) => {
        const isSidebarKept = headers['x-yak-keeps-sidebar'] === '1' && headers['x-inertia-except-once-props'] === 'threadList,nav';
        const { threadList: _list, nav: _nav, ...props } = saved.props;

        return { json: { ...saved, url: ADDRESS, props: { ...props, listTab, thread, ...(isSidebarKept ? {} : { threadList, nav }) } }, headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' } };
    };
    let release = (): void => {};
    const held = new Promise<void>((resolve) => (release = resolve));
    yak.answer('GET', `${ADDRESS}/events`, { json: saved.answers!['/threads/thread01/events'] });
    yak.answer('GET', ADDRESS, async (sent, headers) => {
        await held;

        return answer(sent, headers);
    });

    /**
     * Leaves the background reads of both pages open. Inertia writes such an answer over the wrong page when it lands
     * together with Back or Forward, so a test that uses those must not depend on its moment.
     */
    const answerOnlyClicks = (): void => {
        yak.answer('GET', ADDRESS, (sent, headers) => (headers['x-yak-keeps-sidebar'] === '1' ? answer(sent, headers) : new Promise(() => {})));
        yak.answer('GET', '/threads/new', (_, headers) => (headers['x-inertia-partial-data'] === undefined ? undefined : new Promise(() => {})));
    };

    return { title, answer, answerOnlyClicks, release, row: page.getByTestId('thread-title-unread01').first() };
}

test('a thread loads while the pointer rests on its row, so the click shows it without an opening page', async ({ yak, page }) => {
    const { title, release, row } = await openList(yak, page);
    release();
    const loaded = page.waitForResponse((response) => response.url().endsWith(ADDRESS));
    await row.hover();
    const headers = (await loaded).request().headers();
    await (await loaded).finished();
    expect(headers.purpose).toBe('prefetch');
    expect(headers['x-yak-keeps-sidebar']).toBe('1');
    expect(yak.sentTo('POST', `${ADDRESS}/seen`)).toHaveLength(0);
    const whole: Record<string, string>[] = [];
    page.on('request', (request) => {
        const sent = request.headers();
        if (request.url().endsWith(ADDRESS) && sent.purpose === undefined && sent['x-inertia-partial-component'] === undefined) {
            whole.push(sent);
        }
    });
    await page.evaluate(() => {
        new MutationObserver(() => {
            if (document.querySelector('[data-testid="thread-opening"]')) {
                document.body.dataset.sawOpening = 'yes';
            }
        }).observe(document.body, { childList: true, subtree: true });
    });

    await row.click();

    await expect(page.getByTestId('thread-title')).toHaveText(title);
    await expect(page.locator('body')).not.toHaveAttribute('data-saw-opening');
    await yak.waitForSent('POST', `${ADDRESS}/seen`);
    // The page came from the hover, so it reads itself again, now with the sidebar.
    await expect.poll(() => whole.length).toBeGreaterThan(0);
    expect(whole[0]['x-yak-keeps-sidebar']).toBeUndefined();
});

test('a click before the answer shows the title at once, and the thread is seen only when it is there', async ({ yak, page }) => {
    const { title, release, row } = await openList(yak, page);

    await row.click();

    await expect(page.getByTestId('thread-opening').getByRole('heading')).toHaveText(title);
    await expect(page.getByTestId('thread-conversation-loading')).toBeVisible();
    await expect(page).toHaveURL(new RegExp(`${ADDRESS}$`));
    expect(yak.sentTo('POST', `${ADDRESS}/seen`)).toHaveLength(0);
    // The press and the click share one load.
    expect(yak.sentTo('GET', ADDRESS)).toHaveLength(1);

    release();

    await expect(page.getByTestId('thread-title')).toHaveText(title);
    await expect(page.getByTestId('thread-opening')).toHaveCount(0);
    await yak.waitForSent('POST', `${ADDRESS}/seen`);
});

for (const [name, open] of [['a click', (row: Locator) => row.click()], ['the keyboard', (row: Locator) => row.press('Enter')]] as const) {
    test(`${name} before the answer keeps the sidebar, and the server does not build it again`, async ({ yak, page }) => {
        const { release, row } = await openList(yak, page, (props) => {
            // A thread that needs an owner is on Mine for everybody, though its own tab is Everyone. Its group starts folded; this person opened it.
            const { threads } = props.threadList;
            props.threadList.collapsedGroups = ['state:merged', 'open:no_owner'];
            props.threadList.needsOwner = threads.splice(threads.findIndex((candidate: { id: string }) => candidate.id === 'unread01'), 1);
        }, 'everyone');
        const asked = page.waitForRequest((request) => request.url().endsWith(ADDRESS));

        await open(row.locator('xpath=ancestor::a'));

        await expect(page.getByTestId('thread-opening')).toBeVisible();
        expect((await asked).headers()['x-inertia-except-once-props']).toBe('threadList,nav');
        release();
        await yak.waitForSent('POST', `${ADDRESS}/seen`);
        await expect(row).toBeVisible();
        // Reading the list of another tab is how the sidebar leaves Mine.
        expect(yak.sentTo('GET', '/threads/list').filter((sent) => sent.query.filter === 'everyone')).toHaveLength(0);
    });
}

test('news for the page that is left does not keep the opening page away', async ({ yak, page, live }) => {
    let showOpeningPage = (): void => {};
    const held = new Promise<void>((resolve) => (showOpeningPage = resolve));
    await page.route('**/Opening-*.js', async (route) => {
        await held;
        await route.fallback();
    });
    const { title, row } = await openList(yak, page, (props) => {
        props.myPullRequests = { state: 'ready', data: [], updatedAt: null, error: null };
    });
    await expect.poll(() => live.hasSubscriber('private-user.1')).toBe(true);
    await page.evaluate(() => {
        document.addEventListener('inertia:before', (event) => {
            if ((event as CustomEvent<{ visit: { async: boolean } }>).detail.visit.async) {
                document.body.dataset.askedAgain = 'yes';
            }
        });
    });

    await row.click();
    live.send('private-user.1', 'remote.changed', { props: ['myPullRequests'] });
    await expect(page.locator('body')).toHaveAttribute('data-asked-again');
    showOpeningPage();

    await expect(page.getByTestId('thread-opening').getByRole('heading')).toHaveText(title);
    // The visit of the page itself is the only one.
    expect(yak.sentTo('GET', '/threads/new')).toHaveLength(1);
});

for (const [name, failure] of [['a server error', { status: 500, body: 'Server Error' }], ['a lost connection', null]] as const) {
    test(`${name} shows on the opening page, and Retry opens the thread`, async ({ yak, page }) => {
        const { title, answer, row } = await openList(yak, page);
        if (failure === null) {
            await page.route(`**${ADDRESS}`, (route) => route.abort());
        } else {
            yak.answer('GET', ADDRESS, failure);
        }

        await row.click();

        await expect(page.getByTestId('job-failure')).toContainText('Could not open this thread');
        await expect(page.getByTestId('thread-opening').getByRole('heading')).toHaveText(title);
        await expect(page.getByTestId('thread-conversation-loading')).toHaveCount(0);

        await page.unroute(`**${ADDRESS}`);
        yak.answer('GET', ADDRESS, answer);
        await page.getByTestId('job-failure').getByRole('button', { name: 'Retry' }).click();

        await expect(page.getByTestId('thread-title')).toHaveText(title);
    });
}

for (const [name, failure] of [['a server error', { status: 500, body: 'Server Error' }], ['a lost connection', null]] as const) {
    test(`${name} under the pointer stays silent, and the click asks again`, async ({ yak, page }) => {
        const { title, answer, row } = await openList(yak, page);
        if (failure === null) {
            await page.route(`**${ADDRESS}`, (route) => route.abort());
        } else {
            yak.answer('GET', ADDRESS, failure);
        }
        const ended = failure === null ? page.waitForEvent('requestfailed') : page.waitForResponse((response) => response.url().endsWith(ADDRESS)).then((response) => response.finished());
        await row.hover();
        await ended;
        await expect(page.getByText(/Could not reach the server|Something went wrong/)).toHaveCount(0);

        await page.unroute(`**${ADDRESS}`);
        yak.answer('GET', ADDRESS, answer);
        await row.click();

        await expect(page.getByTestId('thread-title')).toHaveText(title);
    });
}

test('going back while a thread loads stays there, and forward opens the thread', async ({ yak, page }) => {
    const { title, release, row } = await openList(yak, page);
    await row.click();
    await expect(page.getByTestId('thread-opening')).toBeVisible();

    await page.goBack();
    await expect(page.getByTestId('thread-opening')).toHaveCount(0);
    const late = page.waitForResponse((response) => response.url().endsWith(ADDRESS));
    release();
    await (await late).finished();
    await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => setTimeout(resolve))));

    await expect(page).toHaveURL(/\/threads\/new$/);
    await expect(page.getByTestId('thread-title')).toHaveCount(0);

    await page.goForward();

    await expect(page.getByTestId('thread-title')).toHaveText(title);
});

test('another link clicked while a thread loads wins, and the thread is not seen', async ({ yak, page }) => {
    const { release, row } = await openList(yak, page);
    let answerOther = (): void => {};
    const isOtherHeld = new Promise<void>((resolve) => (answerOther = resolve));
    yak.serve('automations/list');
    yak.answer('GET', '/automations', async () => isOtherHeld);
    await row.click();
    await expect(page.getByTestId('thread-opening')).toBeVisible();
    await page.getByTestId('rail-automations').click();
    await yak.waitForSent('GET', '/automations');

    const late = page.waitForResponse((response) => response.url().endsWith(ADDRESS));
    release();
    await (await late).finished();
    await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => setTimeout(resolve))));

    await expect(page.getByTestId('thread-title')).toHaveCount(0);
    answerOther();
    await expect(page).toHaveURL(/\/automations$/);
    await expect(page.getByTestId('thread-opening')).toHaveCount(0);
    expect(yak.sentTo('POST', `${ADDRESS}/seen`)).toHaveLength(0);
});

test('a message that goes on in another thread says so when that thread does not load, and Retry opens it', async ({ yak, page }) => {
    const saved = await yak.open('thread/composer/idle');
    yak.answer('POST', '/threads/thread01/messages', { json: { status: 'sent', redirect: ADDRESS } });
    yak.answer('GET', ADDRESS, { status: 500, body: 'Server Error' });
    await page.getByTestId('thread-composer-input').fill('One more thing');
    await page.getByTestId('thread-composer-input').press('Enter');

    await expect(page.getByTestId('job-failure')).toContainText('Could not open this thread');

    yak.answer('GET', ADDRESS, { json: { ...saved, url: ADDRESS, props: { ...saved.props, thread: { ...saved.props.thread, id: 'unread01', title: 'The next thread' } } }, headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' } });
    await page.getByTestId('job-failure').getByRole('button', { name: 'Retry' }).click();
    await expect(page.getByTestId('thread-title')).toHaveText('The next thread');
});

test('a lost connection says so on a thread that was once loaded ahead, also after back and forward', async ({ yak, page }) => {
    const { answerOnlyClicks, title, row } = await openList(yak, page);
    answerOnlyClicks();
    await row.click();
    await expect(page.getByTestId('thread-title')).toHaveText(title);
    await page.goBack();
    await expect(page.getByRole('heading', { name: 'Where to next?' })).toBeVisible();
    await page.goForward();
    await expect(page.getByTestId('thread-title')).toHaveText(title);

    await page.route(`**${ADDRESS}`, (route) => route.abort());
    await row.click();

    await expect(page.getByText('Could not reach the server').first()).toBeVisible();
});

test('a pointer that moves down the list loads one thread at a time, and then the one it rests on', async ({ yak, page }) => {
    const { release, row } = await openList(yak, page);
    const asked: string[] = [];
    page.on('request', (request) => {
        if (request.headers().purpose === 'prefetch' && request.url().includes('/threads/')) {
            asked.push(new URL(request.url()).pathname);
        }
    });
    await row.hover();
    await expect.poll(() => asked).toEqual([ADDRESS]);
    const others = await page.getByTestId('sidebar').locator(`a[href^="/threads/"]:has([data-testid^="thread-title-"]):not([href="${ADDRESS}"])`).all();
    const last = others.slice(0, 3);
    for (const other of last) {
        await other.hover();
        // Longer than the pointer has to rest on a row.
        await page.clock.runFor(200);
    }
    expect(asked).toEqual([ADDRESS]);

    release();

    await expect.poll(() => asked).toEqual([ADDRESS, await last.at(-1)!.getAttribute('href')]);
});

test('a hover loads the messages too, so the click shows them without a skeleton', async ({ yak, page }) => {
    const { release, row, title } = await openList(yak, page);
    release();
    const loaded = page.waitForResponse((response) => response.url().endsWith(ADDRESS));
    await row.hover();
    await (await loaded).finished();
    await yak.waitForSent('GET', `${ADDRESS}/events`);
    await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => setTimeout(resolve))));
    // From here on the server answers nothing about the messages.
    yak.answer('GET', `${ADDRESS}/events`, () => new Promise(() => {}));

    await row.click();

    await expect(page.getByTestId('thread-title')).toHaveText(title);
    await expect(page.getByTestId('thread-conversation-loading')).toHaveCount(0);
});

test('a thread that was opened or changed since is loaded again', async ({ yak, page }) => {
    const { answerOnlyClicks, row, title } = await openList(yak, page);
    answerOnlyClicks();
    const ahead: string[] = [];
    page.on('request', (request) => {
        if (request.url().endsWith(ADDRESS) && request.headers().purpose === 'prefetch') {
            ahead.push(request.url());
        }
    });
    const hover = async () => {
        await page.getByTestId('rail-automations').hover();
        await row.hover();
        await page.clock.runFor(200);
    };
    await hover();
    await expect.poll(() => ahead.length).toBe(1);

    // An action flushes what was loaded ahead of it.
    const starred = page.waitForResponse((response) => response.url().endsWith(`${ADDRESS}/star`));
    await page.getByTestId('thread-star-unread01').first().click();
    await (await starred).finished();
    await hover();
    await expect.poll(() => ahead.length).toBe(2);

    // So does opening it: the page has the unread line of that visit.
    await row.click();
    await expect(page.getByTestId('thread-title')).toHaveText(title);
    await page.goBack();
    await expect(page.getByTestId('thread-title')).toHaveCount(0);
    await hover();
    await expect.poll(() => ahead.length).toBe(3);
});

test('a modifier click, a middle click and a finger that scrolls the list load nothing ahead', async ({ yak, page }) => {
    const { row } = await openList(yak, page);
    await page.evaluate(() => document.addEventListener('click', (event) => event.preventDefault(), true));
    await row.dispatchEvent('pointerdown', { button: 0, metaKey: true, bubbles: true });
    await row.dispatchEvent('pointerdown', { button: 1, bubbles: true });
    await row.dispatchEvent('pointerdown', { button: 0, pointerType: 'touch', bubbles: true });
    // A press that does load, sent after the others: their requests would have arrived before this one.
    const other = page.getByTestId('sidebar').locator(`a[href^="/threads/"]:has([data-testid^="thread-title-"]):not([href="${ADDRESS}"])`).first();
    await other.dispatchEvent('pointerdown', { button: 0, pointerType: 'mouse', bubbles: true });
    await yak.waitForSent('GET', (await other.getAttribute('href')) as string);

    expect(yak.sentTo('GET', ADDRESS)).toHaveLength(0);
});

test('a hover on the Everyone tab does not read the list again', async ({ yak, page }) => {
    const { row, release } = await openList(yak, page);
    yak.answer('GET', '/threads/list', { json: yak.props.threadList });
    await pickThreadView(page, 'everyone');
    await yak.waitForSent('GET', '/threads/list');
    await expect(row).toBeVisible();
    release();
    const reads = yak.sentTo('GET', '/threads/list').length;

    const loaded = page.waitForResponse((response) => response.url().endsWith(ADDRESS));
    await row.hover();
    await (await loaded).finished();
    await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => setTimeout(resolve))));

    expect(yak.sentTo('GET', '/threads/list')).toHaveLength(reads);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('a tap in the drawer shows the opening page, clear of the menu button', async ({ yak, page }) => {
        const { title, release } = await openList(yak, page);
        await page.getByTestId('mobile-nav-trigger').click();
        await page.getByTestId('mobile-section-threads').click();
        await page.getByTestId('mobile-nav').getByTestId('thread-title-unread01').first().tap();

        const heading = page.getByTestId('thread-opening').getByRole('heading');
        await expect(heading).toHaveText(title);
        await expect(page.getByTestId('mobile-nav')).toHaveCount(0);
        const [button, text] = await Promise.all([page.getByTestId('mobile-nav-toggle').boundingBox(), heading.boundingBox()]);
        expect(text!.x).toBeGreaterThanOrEqual(button!.x + button!.width);

        release();

        await expect(page.getByTestId('thread-title')).toHaveText(title);
    });
});
