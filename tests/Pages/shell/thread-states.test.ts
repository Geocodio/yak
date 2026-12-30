import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';
import { answerThreadList, closeViewMenu, pickThreadFilter, pickThreadView } from './helpers.ts';

type Json = any; // eslint-disable-line @typescript-eslint/no-explicit-any

/** The saved list as a server with thread states sends it: one row per state, a merged thread, a dusty one and a pull request without a thread. */
function withStates(props: { threadList: Json }, change: (list: Json) => void = () => {}): void {
    const list = props.threadList;
    const row = (id: string): Json => [...list.needsYou, ...list.threads].find((candidate: Json) => candidate.id === id);
    const set = (id: string, viewerState: string, stateLine: string, extra: Json = {}) => Object.assign(row(id), { viewerState, stateLine, isDusty: false, idleDays: null, ...extra });

    set('blocked1', 'needs_you', 'Your token stopped working', { isFailed: true });
    set('unread01', 'review_for_you', 'Checks passed · your review');
    set('alone01', 'ready_to_merge', 'You approved · checks passed');
    set('shared01', 'your_turn', 'Yak replied');
    set('parent01', 'working', 'Writing tests');
    set('slack001', 'waiting_on_others', 'Waiting on Ana’s review');
    set('linear01', 'your_turn', 'Idle 9 days · Yak replied', { isDusty: true, idleDays: 9, group: 'older' });
    list.merged = [{ ...row('alone01'), id: 'merged01', title: 'Merged work', viewerState: 'merged', stateLine: 'Merged 2h ago' }];
    list.unthreadedPullRequests = { state: 'fresh', items: [{ repo: 'acme/app', number: 402, title: 'Bump guzzle to 7.9', url: 'https://github.com/acme/app/pull/402', isDraft: true, updatedAt: '2026-03-01T09:00:00Z' }] };
    list.grouping = 'state';
    list.collapsedGroups = ['state:merged'];
    list.attentionCount = 2;
    change(list);
}

const groupsShown = (yak: Yak) => yak.page.locator('section[data-testid^="thread-group-"]').evaluateAll((sections) => sections.map((section) => (section as HTMLElement).dataset.testid));

test('grouped by state, what needs the person comes first, and what is done stands below a line', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => withStates(props, (list) => (list.needsOwner = [{ ...list.threads[0], id: 'free0001', title: 'Alert without an owner' }])));

    await expect.poll(() => groupsShown(yak)).toEqual([
        'thread-group-needs-you',
        'thread-group-turn',
        'thread-group-in-progress',
        'thread-group-waiting-on-others',
        'thread-group-pull-requests',
        'thread-group-merged',
        'thread-group-dust',
        'thread-group-no-owner',
    ]);
    await expect(page.getByTestId('thread-group-turn').locator('[data-thread-row]')).toHaveCount(3);
    await expect(page.getByTestId('thread-group-merged').getByRole('heading')).toHaveCSS('border-top-width', '1px');
    await expect(page.getByTestId('thread-group-dust').getByRole('heading')).toHaveCSS('border-top-width', '0px');
    // What is done and what nobody owns start folded, with their counts still showing.
    await expect(page.getByTestId('thread-group-toggle-merged')).toHaveText('Done today1');
    await expect(page.getByTestId('thread-group-toggle-no-owner')).toHaveText('Without an owner1');
    await expect(page.getByTestId('thread-row-merged01')).toHaveCount(0);
    await expect(page.getByTestId('thread-row-free0001')).toHaveCount(0);
    await page.getByTestId('thread-view-menu').click();
    await expect(page.getByTestId('view-group')).toContainText('State');
});

test('the badge counts what needs the person and what they review', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => withStates(props));

    await expect(page.getByTestId('rail-threads-badge')).toHaveText('2');
});

test('a folded group still shows the open thread, and only that one', async ({ yak, page }) => {
    await yak.open('thread/working', ({ threadList }: Json) => {
        const [open] = threadList.threads;
        threadList.threads = [];
        threadList.merged = [{ ...open, viewerState: 'merged' }, { ...open, id: 'merged02', title: 'Merged earlier', viewerState: 'merged' }];
    });
    const group = page.getByTestId('thread-group-merged');

    await expect(page.getByTestId('thread-group-toggle-merged')).toHaveAttribute('aria-expanded', 'false');
    await expect(group.locator('[data-thread-row]')).toHaveCount(1);
    await expect(group.getByTestId('thread-row-thread01')).toBeVisible();
    await expect(group.getByTestId('thread-group-count')).toHaveText('2');
});

test('says when nothing waits for the person, and how much Yak does meanwhile', async ({ yak, page }) => {
    const onlyWork = (props: { threadList: Json }, count: number) => withStates(props, (list) => {
        const working = list.threads.find((row: Json) => row.id === 'parent01');
        Object.assign(list, { needsYou: [], threads: Array.from({ length: count }, (_, index) => ({ ...working, id: `works${index}`, children: [] })) });
    });
    const calm = page.getByTestId('thread-list-calm');

    await yak.open('threads/new', (props) => onlyWork(props, 2));
    await expect(calm).toContainText('Nothing is waiting for you');
    await expect(calm).toContainText('Yak is busy with 2 threads.');

    // One step to do ends the calm.
    await yak.open('threads/new', (props) => withStates(props));
    await expect(page.getByTestId('thread-group-needs-you')).toBeVisible();
    await expect(calm).toHaveCount(0);

    await yak.open('threads/new', (props) => onlyWork(props, 1));
    await expect(calm).toContainText('Yak is busy with 1 thread.');

    // What a filter hides may wait for the person.
    answerThreadList(yak, { everyone: yak.props.threadList });
    await pickThreadFilter(page, 'source', 'dashboard');
    await expect(page.getByTestId('thread-row-works0')).toBeVisible();
    await expect(calm).toHaveCount(0);
});

test('a folded group stays folded on the account', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => withStates(props));

    await page.getByTestId('thread-group-toggle-turn').click();

    await expect(page.getByTestId('thread-row-unread01')).toHaveCount(0);
    await expect(page.getByTestId('thread-group-toggle-turn')).toHaveAttribute('aria-expanded', 'false');
    const sent = await yak.waitForSent('PATCH', '/settings/thread-list');
    expect(sent.body).toEqual({ collapsed: ['state:merged', 'state:turn'] });

    await yak.open('threads/new', (props) => withStates(props, (list) => (list.collapsedGroups = sent.body.collapsed)));

    await expect(page.getByTestId('thread-group-turn')).toBeVisible();
    await expect(page.getByTestId('thread-row-unread01')).toHaveCount(0);
    await page.getByTestId('thread-group-toggle-merged').click();
    await expect(page.getByTestId('thread-row-merged01')).toBeVisible();
});

test('grouped by date, the day groups come back with the pull requests last, and the choice is saved', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => withStates(props));

    await page.getByTestId('thread-view-menu').click();
    await page.getByTestId('view-group').click();
    await page.getByTestId('view-group-date').click();

    await expect.poll(() => groupsShown(yak)).toEqual(['thread-group-today', 'thread-group-older', 'thread-group-pull-requests']);
    await expect(page.getByTestId('view-group-date')).toHaveAttribute('aria-checked', 'true');
    await closeViewMenu(page);
    // The state icon stays on every row.
    await expect(page.getByTestId('thread-group-today').getByRole('img', { name: 'Review for you' })).toBeVisible();
    expect((await yak.waitForSent('PATCH', '/settings/thread-list')).body).toEqual({ grouping: 'date', subgroup: null });
});

test('a pull request without a thread shows its repository and number, and Continue starts a thread on it', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => withStates(props));
    await page.evaluate(() => window.addEventListener('yak:open-new-thread', (event) => ((window as unknown as { opened: unknown }).opened = (event as CustomEvent).detail)));
    const row = page.getByTestId('pull-request-row-acme/app#402');

    await expect(row).toContainText('Bump guzzle to 7.9');
    await expect(row).toContainText('app #402, draft');
    await expect(row.getByRole('link', { name: 'Bump guzzle to 7.9' })).toHaveAttribute('href', 'https://github.com/acme/app/pull/402');
    await row.hover();
    await row.getByRole('button', { name: 'Continue #402 in a new thread' }).click();

    await expect.poll(() => page.evaluate(() => (window as unknown as { opened: unknown }).opened)).toEqual({ pullRequest: { repo: 'acme/app', number: 402 } });
});

test('a dusty row keeps its state, fades and shows how long it has been idle', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => withStates(props));
    const dust = page.getByTestId('thread-group-dust');

    await expect(dust.getByTestId('thread-idle-linear01')).toHaveText('9d idle');
    await expect(dust.getByRole('img', { name: 'Your turn, idle' })).toBeVisible();
    await expect(page.getByTestId('thread-title-linear01')).toHaveClass(/text-muted/);
});

test('a list change on the live channel moves the row to its new group', async ({ yak, page, live }) => {
    const saved = await yak.open('threads/new', (props) => withStates(props));
    await expect(page.getByTestId('thread-group-waiting-on-others').getByTestId('thread-row-slack001')).toBeVisible();
    await expect.poll(() => live.hasSubscriber('private-user.1')).toBe(true);

    const list = structuredClone(saved.props.threadList);
    Object.assign(list.threads.find((row: Json) => row.id === 'slack001'), { viewerState: 'review_for_you', stateLine: 'Ana requested your review' });
    list.attentionCount = 3;
    answerThreadList(yak, { everyone: list });
    live.send('private-user.1', 'thread-list.changed', {});

    await expect(page.getByTestId('thread-group-turn').getByTestId('thread-row-slack001')).toBeVisible();
    await expect(page.getByTestId('thread-group-waiting-on-others')).toHaveCount(0);
    await expect(page.getByTestId('rail-threads-badge')).toHaveText('3');
});

/** Notes every part of the list that fades in from now on. */
async function recordArrivals(yak: Yak): Promise<() => Promise<string[]>> {
    await yak.page.evaluate(() => {
        const seen: string[] = [];
        (window as unknown as { arrivals: string[] }).arrivals = seen;
        const animate = Element.prototype.animate;
        Element.prototype.animate = function (keyframes, options) {
            if (typeof options === 'object' && options.id === 'list-arrive') {
                seen.push((this as HTMLElement).dataset.listPart ?? '');
            }

            return animate.call(this, keyframes, options);
        };
    });

    return () => yak.page.evaluate(() => (window as unknown as { arrivals: string[] }).arrivals);
}

test('a thread that comes onto the list on the live channel fades in, and the rows already there do not', async ({ yak, page, live }) => {
    const saved = await yak.open('threads/new', (props) => withStates(props));
    await expect(page.getByTestId('thread-row-parent01')).toBeVisible();
    await expect.poll(() => live.hasSubscriber('private-user.1')).toBe(true);
    const arrivals = await recordArrivals(yak);

    const list = structuredClone(saved.props.threadList);
    list.threads.unshift({ ...list.threads.find((row: Json) => row.id === 'parent01'), id: 'arrived1', title: 'Just started', children: [] });
    answerThreadList(yak, { everyone: list });
    live.send('private-user.1', 'thread-list.changed', {});

    await expect(page.getByTestId('thread-row-arrived1')).toBeVisible();
    expect(await arrivals()).toEqual(['row:arrived1']);
});

/** Stops each motion of the list where it starts. `at` then puts all of them at one moment, so a test sees the list halfway. */
async function holdMotion(page: Page): Promise<{ at: (milliseconds: number) => Promise<void> }> {
    await page.evaluate(() => {
        const held: Animation[] = [];
        (window as unknown as { held: Animation[] }).held = held;
        const animate = Element.prototype.animate;
        Element.prototype.animate = function (keyframes, options) {
            const animation = animate.call(this, keyframes, options);
            animation.pause();
            held.push(animation);

            return animation;
        };
    });

    return { at: (milliseconds) => page.evaluate((time) => (window as unknown as { held: Animation[] }).held.forEach((animation) => (animation.currentTime = time)), milliseconds) };
}

/** Every line of text that a person can read in the list now, with its place. */
const readableLines = (page: Page) => page.getByTestId('thread-list-panel').locator('.overflow-y-auto').evaluate((list) => {
    const lines: { text: string; top: number; bottom: number; left: number; right: number }[] = [];
    const walker = document.createTreeWalker(list, NodeFilter.SHOW_TEXT);

    while (walker.nextNode()) {
        const range = document.createRange();
        range.selectNodeContents(walker.currentNode);
        const { top, bottom, left, right, width } = range.getBoundingClientRect();
        let opacity = 1;
        for (let element = walker.currentNode.parentElement; element !== null && element !== list; element = element.parentElement) {
            opacity *= Number(getComputedStyle(element).opacity);
        }
        if (width > 1 && opacity > 0.05 && walker.currentNode.parentElement?.closest('.sr-only') === null) {
            lines.push({ text: walker.currentNode.textContent?.trim() ?? '', top, bottom, left, right });
        }
    }

    return lines;
});

test('while a thread changes its group, no text of the list is printed over other text', async ({ yak, page, live }) => {
    await page.setViewportSize({ width: 1280, height: 1000 });
    const saved = await yak.open('threads/new', (props) => withStates(props));
    await expect(page.getByTestId('thread-row-slack001')).toBeVisible();
    await expect.poll(() => live.hasSubscriber('private-user.1')).toBe(true);
    const placeOf = (part: string) => page.locator(`[data-list-part="${part}"]`).evaluate((element) => Math.round(element.getBoundingClientRect().top));
    const staying = ['row:blocked1', 'title:state:in_progress', 'row:parent01', 'title:state:dust'];
    const before = await Promise.all(staying.map(placeOf));
    const motion = await holdMotion(page);

    // One thread wants a review and another one ends, at the same moment.
    const list = structuredClone(saved.props.threadList);
    Object.assign(list.threads.find((row: Json) => row.id === 'slack001'), { viewerState: 'review_for_you', stateLine: 'Ana requested your review' });
    list.threads = list.threads.filter((row: Json) => row.id !== 'shared01');
    answerThreadList(yak, { everyone: list });
    live.send('private-user.1', 'thread-list.changed', {});
    await expect(page.getByTestId('thread-group-turn').getByTestId('thread-row-slack001')).toBeAttached();

    // The titles start where they stood, as the rows do.
    await motion.at(0);
    expect(await Promise.all(staying.map(placeOf))).toEqual(before);

    for (const moment of [0, 45, 90, 130, 170, 210, 250, 290, 340, 400, 1000]) {
        await motion.at(moment);
        const lines = await readableLines(page);
        const printedOver = lines.flatMap((one, index) => lines.slice(index + 1).filter((other) => Math.min(one.bottom, other.bottom) - Math.max(one.top, other.top) > 2 && Math.min(one.right, other.right) - Math.max(one.left, other.left) > 1).map((other) => `${one.text} / ${other.text}`));
        expect(printedOver, `after ${moment} ms`).toEqual([]);
    }
});

test('with reduced motion the list changes at once', async ({ yak, page, live }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const saved = await yak.open('threads/new', (props) => withStates(props));
    await expect.poll(() => live.hasSubscriber('private-user.1')).toBe(true);
    const arrivals = await recordArrivals(yak);

    const list = structuredClone(saved.props.threadList);
    Object.assign(list.threads.find((row: Json) => row.id === 'slack001'), { viewerState: 'review_for_you', stateLine: 'Ana requested your review' });
    answerThreadList(yak, { everyone: list });
    live.send('private-user.1', 'thread-list.changed', {});

    await expect(page.getByTestId('thread-group-turn').getByTestId('thread-row-slack001')).toBeVisible();
    expect(await arrivals()).toEqual([]);
});

test('a row that arrives in a folded group shows plainly when the group is unfolded later', async ({ yak, page, live }) => {
    const saved = await yak.open('threads/new', (props) => withStates(props));
    await expect(page.getByTestId('thread-group-toggle-merged')).toBeVisible();
    await expect.poll(() => live.hasSubscriber('private-user.1')).toBe(true);

    const list = structuredClone(saved.props.threadList);
    list.merged.push({ ...list.merged[0], id: 'merged02', title: 'Merged just now' });
    answerThreadList(yak, { everyone: list });
    live.send('private-user.1', 'thread-list.changed', {});
    await expect(page.getByTestId('thread-group-merged').getByTestId('thread-group-count')).toHaveText('2');

    const arrivals = await recordArrivals(yak);
    await page.getByTestId('thread-group-toggle-merged').click();
    await expect(page.getByTestId('thread-row-merged02')).toBeVisible();
    expect(await arrivals()).toEqual([]);
});

test('switching back to Mine never plays the arrival for rows the refetch adds to the list the page brought', async ({ yak, page }) => {
    const saved = await yak.open('threads/new', (props) => withStates(props));
    const list = structuredClone(saved.props.threadList);
    list.threads.unshift({ ...list.threads.find((row: Json) => row.id === 'parent01'), id: 'fetched1', title: 'Only in the refetch', children: [] });
    answerThreadList(yak, { everyone: list });

    await pickThreadView(page, 'everyone');
    await expect(page.getByTestId('thread-row-fetched1')).toBeVisible();
    const arrivals = await recordArrivals(yak);
    await pickThreadView(page, 'mine');

    // The tab shows the list the page brought, then the refetch puts the extra row back.
    await expect.poll(() => yak.sentTo('GET', '/threads/list').length).toBeGreaterThan(1);
    await expect(page.getByTestId('thread-row-fetched1')).toBeVisible();
    expect(await arrivals()).toEqual([]);
});

test('the way back to Mine never plays the arrival either, when the refetch starts before the page draws its own list', async ({ yak, page }) => {
    await yak.open('thread/working', (props: Json) => {
        props.listTab = 'everyone';
        const list = structuredClone(props.threadList);
        list.threads.unshift({ ...list.threads[0], id: 'fetched1', title: 'Only in the refetch', children: [] });
        answerThreadList(yak, { everyone: list });
    });
    await expect(page.getByTestId('thread-row-fetched1')).toBeVisible();
    const arrivals = await recordArrivals(yak);
    // A busy browser may run a timer of 0 ms before React draws; as a microtask it always does.
    await page.evaluate(() => {
        const setTimer = window.setTimeout.bind(window);
        window.setTimeout = ((callback: () => void, delay?: number) => (delay === 0 ? (queueMicrotask(callback), 0) : setTimer(callback, delay))) as typeof window.setTimeout;
    });
    const before = yak.sentTo('GET', '/threads/list').length;
    await page.getByTestId('thread-list-back-button').click();

    await expect.poll(() => yak.sentTo('GET', '/threads/list').length).toBeGreaterThan(before);
    await expect(page.getByTestId('thread-list-back')).toHaveCount(0);
    await expect(page.getByTestId('thread-row-fetched1')).toBeVisible();
    expect(await arrivals()).toEqual([]);
});

test('a tab whose first load fails shows its rows plainly when a later refresh brings them', async ({ yak, page, live }) => {
    const saved = await yak.open('threads/new', (props) => withStates(props));
    await expect.poll(() => live.hasSubscriber('private-user.1')).toBe(true);
    const list = structuredClone(saved.props.threadList);
    list.threads.unshift({ ...list.threads.find((row: Json) => row.id === 'parent01'), id: 'everyone1', title: 'Started by someone else', children: [] });
    let isDown = true;
    yak.answer('GET', '/threads/list', () => (isDown ? { status: 500, json: {} } : { json: list }));

    await pickThreadView(page, 'everyone');
    await yak.waitForSent('GET', '/threads/list');
    await expect(page.getByTestId('thread-list-loading')).toHaveCount(0);
    await expect(page.getByTestId('thread-list-failed')).toContainText('Could not load this list.');
    const arrivals = await recordArrivals(yak);
    isDown = false;
    live.send('private-user.1', 'thread-list.changed', {});

    await expect(page.getByTestId('thread-row-everyone1')).toBeVisible();
    await expect(page.getByTestId('thread-list-failed')).toHaveCount(0);
    expect(await arrivals()).toEqual([]);
});

test('the builds of an idea stand under it in a group of their own, apart from its sub-threads', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => withStates(props, (list) => {
        const { children: [child], ...idea } = list.threads.find((row: Json) => row.id === 'parent01');
        const build = (id: string, title: string, viewerState: string, extra: Json = {}): Json => ({ ...idea, id, title, viewerState, stateLine: null, workType: 'change', children: [], ...extra });
        list.threads = list.threads.map((row: Json) => (row.id !== 'parent01' ? row : {
            ...idea, title: 'Offline maps', workType: 'idea', viewerState: 'needs_you', needsYouReason: 'blocked', needsYouLabel: 'Tile cache: Failed', stateLine: 'Tile cache: Failed', isFailed: true, children: [child],
            builds: [build('build001', 'Tile cache', 'needs_you', { isFailed: true }), build('build002', 'Download screen', 'working', { children: [{ ...child, id: 'child002' }] }), build('build003', 'Storage limits', 'merged')],
        }));
    }));
    const idea = page.getByTestId('thread-row-parent01');
    const builds = idea.getByRole('list', { name: 'Builds of Offline maps' });

    await expect(builds.locator('[data-thread-row]')).toHaveCount(3);
    await expect(page.getByTestId('thread-builds-parent01')).toHaveCSS('border-left-style', 'dashed');
    await expect(page.getByTestId('thread-children-parent01')).toHaveCSS('border-left-style', 'solid');
    await expect(page.getByTestId('thread-children-parent01').getByTestId('thread-row-child001')).toBeVisible();
    await expect(builds.getByTestId('thread-row-child002')).toBeVisible();
    await expect(builds.getByTestId('thread-failed-build001')).toBeVisible();
    await expect(page.getByTestId('thread-state-line-parent01')).toHaveText('Tile cache: Failed');
    await expect(builds.getByRole('link', { name: /Tile cache/ })).toHaveAttribute('href', '/threads/build001');

    await idea.getByRole('button', { name: 'Collapse sub-threads and builds' }).click();
    await expect(builds).toHaveCount(0);
    await expect(page.getByTestId('thread-toggle-parent01')).toHaveText('4');
});
