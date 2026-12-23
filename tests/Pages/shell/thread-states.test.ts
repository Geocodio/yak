import { expect, test, type Yak } from '../support/yak.ts';
import { answerThreadList, closeViewMenu, pickThreadView } from './helpers.ts';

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

test('grouped by state, the groups follow the priority of the states, and the badge counts needs you and review for you', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => withStates(props));

    await expect.poll(() => groupsShown(yak)).toEqual([
        'thread-group-needs-you',
        'thread-group-review-for-you',
        'thread-group-ready-to-merge',
        'thread-group-your-turn',
        'thread-group-working',
        'thread-group-waiting-on-others',
        'thread-group-merged',
        'thread-group-dust',
        'thread-group-pull-requests',
    ]);
    await expect(page.getByTestId('thread-group-needs-you').getByRole('img', { name: 'Needs you: failed' })).toBeVisible();
    await expect(page.getByTestId('thread-state-line-unread01')).toHaveText('Checks passed · your review');
    // Merged starts folded, with its count still showing.
    await expect(page.getByTestId('thread-row-merged01')).toHaveCount(0);
    await expect(page.getByTestId('thread-group-merged').getByTestId('thread-group-count')).toHaveText('1');
    await expect(page.getByTestId('rail-threads-badge')).toHaveText('2');
    await page.getByTestId('thread-view-menu').click();
    await expect(page.getByTestId('view-group')).toContainText('State');
});

test('a folded group stays folded on the account', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => withStates(props));

    await page.getByTestId('thread-group-toggle-review-for-you').click();

    await expect(page.getByTestId('thread-row-unread01')).toHaveCount(0);
    await expect(page.getByTestId('thread-group-toggle-review-for-you')).toHaveAttribute('aria-expanded', 'false');
    const sent = await yak.waitForSent('PATCH', '/settings/thread-list');
    expect(sent.body).toEqual({ collapsed: ['state:merged', 'state:review_for_you'] });

    await yak.open('threads/new', (props) => withStates(props, (list) => (list.collapsedGroups = sent.body.collapsed)));

    await expect(page.getByTestId('thread-group-review-for-you')).toBeVisible();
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
    await expect(row).toContainText('acme/app #402 · draft');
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

    await expect(page.getByTestId('thread-group-review-for-you').getByTestId('thread-row-slack001')).toBeVisible();
    await expect(page.getByTestId('thread-group-waiting-on-others')).toHaveCount(0);
    await expect(page.getByTestId('rail-threads-badge')).toHaveText('3');
});

test('a thread that comes onto the list on the live channel arrives with a short motion, and the rows already there stay still', async ({ yak, page, live }) => {
    const saved = await yak.open('threads/new', (props) => withStates(props));
    await expect(page.getByTestId('thread-row-parent01')).toBeVisible();
    await expect.poll(() => live.hasSubscriber('private-user.1')).toBe(true);

    const list = structuredClone(saved.props.threadList);
    list.threads.unshift({ ...list.threads.find((row: Json) => row.id === 'parent01'), id: 'arrived1', title: 'Just started', children: [] });
    answerThreadList(yak, { everyone: list });
    live.send('private-user.1', 'thread-list.changed', {});

    await expect(page.getByTestId('thread-row-arrived1').getByRole('link').first()).toHaveClass(/thread-row-arrive/);
    await expect(page.getByTestId('thread-row-parent01').getByRole('link').first()).not.toHaveClass(/thread-row-arrive/);
});

/** Notes every row that plays its arrival from now on; the class leaves when the motion ends, so a later look misses it. */
async function recordArrivals(yak: Yak): Promise<() => Promise<string[]>> {
    await yak.page.evaluate(() => {
        const seen: string[] = [];
        (window as unknown as { arrivals: string[] }).arrivals = seen;
        const note = () => document.querySelectorAll('.thread-row-arrive').forEach((link) => {
            const id = link.closest('[data-testid^="thread-row-"]')?.getAttribute('data-testid') ?? '';
            if (!seen.includes(id)) {
                seen.push(id);
            }
        });
        new MutationObserver(note).observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['class'] });
    });

    return () => yak.page.evaluate(() => (window as unknown as { arrivals: string[] }).arrivals);
}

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
