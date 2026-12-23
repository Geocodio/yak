import type { Locator, Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';
import { pickThreadView } from './helpers.ts';

const ADDRESS = '/threads/unread01';

/** As the server marks what a browser keeps between pages. */
const onceProps = { threadList: { prop: 'threadList', expiresAt: null }, nav: { prop: 'nav', expiresAt: null } };

/**
 * The new thread page with a list, and a thread in that list that the server answers when the test lets it. As the real
 * server does, it leaves the sidebar out for a browser that says that it has it.
 */
async function openList(yak: Yak, page: Page, change?: (props: Yak['props']) => void, listTab = 'mine') {
    const saved = savedPage('thread/conversation/long');
    await yak.open('threads/new', change, undefined, (list) => Object.assign(list, { onceProps, version: saved.version }));
    const { starred, needsYou, needsOwner, threads } = yak.props.threadList;
    const { title } = [...starred, ...needsYou, ...(needsOwner ?? []), ...threads].find((row: { id: string }) => row.id === 'unread01') as { title: string };
    const { threadList, nav } = yak.props;
    const thread = { ...saved.props.thread, id: 'unread01', title };
    const answer = (_: unknown, headers: Record<string, string>) => {
        const isSidebarKept = headers['x-yak-keeps-sidebar'] === '1' && headers['x-inertia-except-once-props'] === 'threadList,nav';
        const { threadList: _list, nav: _nav, ...props } = saved.props;

        return { json: { ...saved, onceProps, url: ADDRESS, props: { ...props, listTab, thread, ...(isSidebarKept ? {} : { threadList, nav }) } }, headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' } };
    };
    let release = (): void => {};
    const held = new Promise<void>((resolve) => (release = resolve));
    yak.answer('GET', `${ADDRESS}/events`, { json: saved.answers!['/threads/thread01/events'] });
    yak.answer('GET', ADDRESS, async (sent, headers) => {
        await held;

        return answer(sent, headers);
    });

    return { title, answer, release, row: page.getByTestId('thread-title-unread01').first() };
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
            // A thread that needs an owner is on Mine for everybody, though its own tab is Everyone.
            const { threads } = props.threadList;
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

test('a modifier click, a middle click and a finger that scrolls the list load nothing ahead', async ({ yak, page }) => {
    const { row } = await openList(yak, page);
    await page.evaluate(() => document.addEventListener('click', (event) => event.preventDefault(), true));
    await row.dispatchEvent('pointerdown', { button: 0, metaKey: true, bubbles: true });
    await row.dispatchEvent('pointerdown', { button: 1, bubbles: true });
    await row.dispatchEvent('pointerdown', { button: 0, pointerType: 'touch', bubbles: true });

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
        await page.getByTestId('mobile-nav-toggle').click();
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
