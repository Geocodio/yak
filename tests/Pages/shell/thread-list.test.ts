import { expect, test } from '../support/yak.ts';
import { answerThreadList, closeViewMenu, openThreadFilter, pickThreadFilter, pickThreadView } from './helpers.ts';

/** What the server sends for the Everyone tab, and for the same tab with only the picked sources. */
async function openWithLists(yak: Parameters<Parameters<typeof test>[2]>[0]['yak']) {
    const saved = await yak.open('threads/new');
    const everyone = saved.answers!['/threads/list?filter=everyone'];
    const onlyFrom = (sources: string[]) => ({ ...everyone, threads: everyone.threads.filter((row: { source: { key: string } }) => sources.includes(row.source.key)) });
    answerThreadList(yak, { everyone, picked: onlyFrom });

    return { saved, everyone, onlyFrom };
}

test('says that threads show up here when there are none', async ({ yak, page }) => {
    await yak.open('threads/new-not-ready');

    await expect(page.getByTestId('thread-list-quiet-empty')).toBeVisible();
    await expect(page.getByTestId('rail-threads-badge')).toHaveCount(0);
});

test('a finished unseen thread stays in its date group with an unread mark', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => {
        props.threadList!.grouping = 'date';
    });

    await expect(page.getByTestId('thread-group-today').getByTestId('thread-row-unread01')).toBeVisible();
    await expect(page.getByTestId('thread-unread-unread01')).toBeVisible();
    await expect(page.getByTestId('thread-group-needs-you')).toHaveCount(0);
    // Only the blocked thread needs the person, so the badge counts one, and the blocked row says why in its date group.
    await expect(page.getByTestId('rail-threads-badge')).toHaveText('1');
    await expect(page.getByTestId('thread-row-blocked1')).toContainText('Fix token');
});

test('the Everyone tab shows teammates and who started a thread', async ({ yak, page }) => {
    await openWithLists(yak);

    await expect(page.getByTestId('thread-row-team0001')).toHaveCount(0);
    await pickThreadView(page, 'everyone');

    await expect(page.getByTestId('thread-row-team0001')).toBeVisible();
    await expect(page.getByTestId('thread-source-team0002')).toHaveText('Slack');
    await expect(page.getByTestId('thread-starter-team0002')).toHaveText('SL');
    await expect(page.getByTestId('thread-starter-team0001').locator('img')).toBeVisible();
});

test('the Everyone tab keeps its own list when the server says the list changed', async ({ yak, page, live }) => {
    const saved = await yak.open('threads/new');
    await expect.poll(() => live.hasSubscriber('private-user.1')).toBe(true);
    const everyone = saved.answers!['/threads/list?filter=everyone'];
    yak.answer('GET', '/threads/list', ({ query }) => ({ json: query.filter === 'everyone' ? everyone : saved.props.threadList }));
    await pickThreadView(page, 'everyone');
    await expect(page.getByTestId('thread-row-team0001')).toBeVisible();

    everyone.threads.find((row: { id: string }) => row.id === 'team0001').title = 'Renamed by a teammate';
    live.send('private-user.1', 'thread-list.changed', {});

    await expect(page.getByTestId('thread-row-team0001')).toContainText('Renamed by a teammate');
    expect(yak.sentTo('GET', '/threads/list').map(({ query }) => query.filter)).not.toContain('mine');
});

test('a profile picture that fails to load falls back to initials', async ({ yak, page }) => {
    const { everyone } = await openWithLists(yak);
    everyone.threads.find((row: { id: string }) => row.id === 'team0001').starter.avatarUrl = 'https://pictures.example.test/missing.png';

    await pickThreadView(page, 'everyone');

    await expect(page.getByTestId('thread-starter-team0001')).toHaveText('PS');
    await expect(page.getByTestId('thread-starter-team0001').locator('img')).toHaveCount(0);
});

test('a row shows its type, source, repository and state in short, and names the owner of a repository only beside its namesake', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => {
        const row = (id: string) => props.threadList.threads.find((candidate: { id: string }) => candidate.id === id);
        Object.assign(row('unread01'), { repo: 'acme/app', workType: 'research', viewerState: 'review_for_you', stateLine: 'Checks passed · your review' });
        Object.assign(row('alone01'), { repo: 'jane/app' });
        Object.assign(row('slack001'), { repo: 'acme/docs' });
        Object.assign(row('linear01'), { repo: 'workspace', workType: 'idea' });
        row('parent01').children[0].name = 'move-the-tests';
    });

    await expect(page.getByTestId('thread-type-unread01')).toHaveText('Research');
    await expect(page.getByTestId('thread-type-linear01')).toHaveText('Idea');
    await expect(page.getByTestId('thread-state-line-unread01')).toHaveText('Review');
    await expect(page.getByTestId('thread-repo-unread01')).toHaveText('acme/app');
    await expect(page.getByTestId('thread-repo-alone01')).toHaveText('jane/app');
    await expect(page.getByTestId('thread-repo-slack001')).toHaveText('docs');
    await expect(page.getByTestId('thread-row-linear01')).toContainText('No repository');
    await expect(page.getByTestId('thread-title-child001')).toContainText('Move the tests');
});

for (const [stateLine, short, viewerState] of [['Checks passed · your review', 'Review', 'review_for_you'], ['Waiting on Priya Shah', 'Priya’s turn', 'waiting_on_others']]) {
    for (const [kind, repo, isPublic] of [['private', 'acme/customer-notifications-service', false], ['public', 'acme/customer-notifications-service', true], ['repository-less', 'workspace', false]] as const) {
        test(`"${short}" is whole on a teammate's ${kind} row with a pull request and its review`, async ({ yak, page }) => {
            await yak.open('threads/new', (props) => {
                const pullRequest = { number: 1826, url: 'https://github.com/acme/app/pull/1826', state: 'open', ciStatus: 'passing', repo: 'acme/app', additions: 1, deletions: 1, changedFiles: 1, review: { tone: 'ok', mustFix: 0, activity: null } };
                Object.assign(props.threadList.threads.find((row: { id: string }) => row.id === 'unread01'), { repo, isPublic, viewerState, stateLine, pullRequests: [pullRequest], starter: { key: 'user:2', name: 'Priya Shah', avatarUrl: null } });
            });
            const state = page.getByTestId('thread-state-line-unread01');

            await expect(page.getByTestId('thread-starter-unread01')).toBeVisible();
            await expect(state).toHaveText(short);
            // The text's own right edge against every box that could cut it.
            expect(await state.evaluate((element) => {
                const range = document.createRange();
                range.selectNodeContents(element);

                return range.getBoundingClientRect().right - Math.min(element.getBoundingClientRect().right, element.parentElement!.getBoundingClientRect().right);
            })).toBeLessThanOrEqual(0.01);
        });
    }
}

test('a state that is wider than its row ends in an ellipsis', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => {
        Object.assign(props.threadList.threads.find((row: { id: string }) => row.id === 'unread01'), { viewerState: 'needs_you', stateLine: 'Step held · push the release branch of the customer notifications service' });
    });

    const state = page.getByTestId('thread-state-line-unread01');
    await expect(state).toHaveCSS('text-overflow', 'ellipsis');
    expect(await state.evaluate((element) => element.scrollWidth > element.clientWidth && element.getBoundingClientRect().right <= element.parentElement!.getBoundingClientRect().right + 0.01)).toBe(true);
});

test('sub-threads nest under their parent and fold away', async ({ yak, page }) => {
    await yak.open('threads/new');
    const children = page.getByTestId('thread-children-parent01');

    await expect(children).toBeVisible();
    await expect(page.getByTestId('thread-toggle-parent01')).toHaveText('1');
    await page.getByTestId('thread-row-parent01').getByRole('button', { name: 'Collapse sub-threads' }).click();

    await expect(children).toHaveCount(0);
    await expect(page.getByTestId('thread-dots-parent01')).toBeVisible();
    await page.getByTestId('thread-toggle-parent01').click();
    await expect(children).toBeVisible();
});

test('picking a source narrows the list, shows beside the title, and a click there restores it', async ({ yak, page }) => {
    await openWithLists(yak);
    await pickThreadView(page, 'everyone');
    await expect(page.getByTestId('thread-row-linear01')).toBeVisible();

    await openThreadFilter(page, 'source');
    const slack = page.getByTestId('thread-filter-source-slack');
    await slack.click();
    await expect(slack).toHaveAttribute('aria-checked', 'true');
    // The menu stays open, so a second click takes the pick back.
    await slack.click();
    await expect(slack).toHaveAttribute('aria-checked', 'false');
    await slack.click();
    await closeViewMenu(page);

    await expect(page.getByTestId('thread-row-slack001')).toBeVisible();
    await expect(page.getByTestId('thread-row-linear01')).toHaveCount(0);
    await expect(page.getByTestId('thread-view-menu-filters')).toContainText('Slack');

    await page.getByTestId('thread-view-menu-filters').click();

    await expect(page.getByTestId('thread-row-linear01')).toBeVisible();
    await expect(page.getByTestId('thread-view-menu-filters')).toHaveCount(0);
});

test('picked filters survive a page reload', async ({ yak, page }) => {
    await openWithLists(yak);
    await pickThreadFilter(page, 'source', 'slack');
    await expect(page.getByTestId('thread-view-menu-filters')).toContainText('Slack');

    await page.reload();

    await expect(page.getByTestId('thread-view-menu-filters')).toContainText('Slack');
    await expect(page.getByTestId('thread-row-slack001')).toBeVisible();
    await expect(page.getByTestId('thread-row-linear01')).toHaveCount(0);
});

test('a picked filter survives opening a thread and the timed refresh', async ({ yak, page }) => {
    const { saved, everyone } = await openWithLists(yak);
    // The thread that opens is one that the list holds.
    const row = everyone.threads.find((candidate: { id: string }) => candidate.id === 'slack001');
    row.id = 'thread01';
    saved.props.threadList.threads.find((candidate: { id: string }) => candidate.id === 'slack001').id = 'thread01';
    yak.serve('thread/working');
    await pickThreadFilter(page, 'source', 'slack');

    await page.getByTestId('thread-row-thread01').click();
    await expect(page).toHaveURL(/\/threads\/thread01/);
    await page.clock.fastForward(6000);

    await expect(page.getByTestId('thread-view-menu-filters')).toContainText('Slack');
    await expect(page.getByTestId('thread-row-linear01')).toHaveCount(0);
});

test('a picked value with no rows still shows in the menu with a count of zero', async ({ yak, page }) => {
    const { everyone } = await openWithLists(yak);
    answerThreadList(yak, {
        everyone,
        picked: () => ({ ...everyone, threads: [], needsYou: [], starred: [], facets: { ...everyone.facets, sources: everyone.facets.sources.map((source: { key: string }) => ({ ...source, count: 0 })) } }),
    });
    await pickThreadView(page, 'everyone');

    await pickThreadFilter(page, 'source', 'slack');

    await expect(page.getByText('No threads match these filters')).toBeVisible();
    await expect(page.getByTestId('thread-view-menu-filters')).toContainText('Slack');
    await openThreadFilter(page, 'source');
    await expect(page.getByTestId('thread-filter-source-slack')).toHaveAttribute('aria-checked', 'true');
    await expect(page.getByTestId('thread-filter-source-slack-count')).toHaveText('0');
});

test('the open thread never shows the unread mark, even when a turn finishes while it is open', async ({ yak, page }) => {
    const saved = await yak.open('thread/working');
    await expect(page.getByTestId('thread-row-thread01')).toBeVisible();
    await expect(page.getByTestId('thread-unread-thread01')).toHaveCount(0);
    await yak.waitForSent('POST', '/threads/thread01/seen');

    // A newer turn finishes: the server's list now calls the thread unread, and the page marks it seen again.
    const row = saved.props.threadList.threads.find((candidate: { id: string }) => candidate.id === 'thread01');
    row.isUnread = true;
    const before = yak.sentTo('POST', '/threads/thread01/seen').length;
    answerThreadList(yak, { everyone: saved.props.threadList });
    await page.clock.fastForward(61000);

    await expect(page.getByTestId('thread-unread-thread01')).toHaveCount(0);
    await yak.waitForSent('POST', '/threads/thread01/seen', before + 1);
});

test('the open sub-thread shows no unread mark, while an unread sibling does', async ({ yak, page }) => {
    await yak.open('thread/working', (props) => {
        const rows = props.threadList!.threads;
        const [open] = rows.splice(rows.findIndex((row: { id: string }) => row.id === 'thread01'), 1);
        const child = { ...open, isUnread: true, children: [], state: 'working' as const, stateText: 'Working', name: 'Open work' };
        const sibling = { ...child, id: 'sibling1', title: 'Sibling work', name: 'Sibling work' };
        rows.unshift({ ...open, id: 'parent01', title: 'Parent work', isUnread: false, children: [child, sibling] });
    });

    await expect(page.getByTestId('thread-row-sibling1')).toBeVisible();
    await expect(page.getByTestId('thread-unread-sibling1')).toBeVisible();
    await expect(page.getByTestId('thread-row-thread01')).toBeVisible();
    await expect(page.getByTestId('thread-unread-thread01')).toHaveCount(0);
});

test('a long list of sub-threads scrolls inside the sidebar and never makes the page itself scroll', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => {
        const parent = props.threadList.threads.find((row: { id: string }) => row.id === 'parent01');
        parent.children = Array.from({ length: 60 }, (_, index) => ({ ...parent.children[0], id: `child${String(index).padStart(3, '0')}`, title: `Child work ${index}` }));
    });
    const last = page.getByTestId('thread-row-child059');
    await expect(last).toBeAttached();

    await expect.poll(() => last.evaluate((row) => (row.closest('.overflow-y-auto') as HTMLElement).scrollHeight > window.innerHeight)).toBe(true);
    expect(await page.evaluate(() => document.documentElement.scrollHeight - document.documentElement.clientHeight)).toBe(0);
});

test('a sub-thread with a long title never makes the sidebar scroll sideways', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => {
        const parent = props.threadList.threads.find((row: { id: string }) => row.id === 'parent01');
        Object.assign(parent.children[0], { id: 'child001', name: 'Move every checkout service to the new address format and keep the old one readable' });
    });
    const child = page.getByTestId('thread-row-child001');
    await expect(child).toBeVisible();

    expect(await child.evaluate((row) => {
        const list = row.closest('.overflow-y-auto') as HTMLElement;

        return list.scrollWidth - list.clientWidth;
    })).toBe(0);
});

test('a tab that cannot be reached says so over the rows it had, and Try again loads it', async ({ yak, page }) => {
    const { everyone } = await openWithLists(yak);
    let isOffline = true;
    await page.route('**/threads/list?*', (route) => (isOffline ? route.abort('internetdisconnected') : route.fulfill({ json: everyone })));

    await pickThreadView(page, 'everyone');

    const failed = page.getByTestId('thread-list-failed');
    await expect(failed).toContainText('Could not load this list.');
    await expect(page.getByTestId('thread-row-linear01')).toBeVisible();
    await expect(page.getByTestId('thread-row-team0001')).toHaveCount(0);

    // Still offline: the message stays.
    await failed.getByRole('button', { name: 'Try again' }).click();
    await expect(failed).toBeVisible();

    isOffline = false;
    await failed.getByRole('button', { name: 'Try again' }).click();

    await expect(page.getByTestId('thread-row-team0001')).toBeVisible();
    await expect(failed).toHaveCount(0);
});

test('a click and then a key such as Shift draw no outline, and Tab draws one inside the row', async ({ yak, page }) => {
    await yak.open('thread/working');
    const row = page.getByTestId('thread-row-thread01').getByRole('link').first();
    await row.click();
    await expect(row).toBeFocused();

    for (const key of ['Shift', 'Meta', 'Alt', 'a']) {
        await page.keyboard.press(key);
        await expect(row, `after ${key}`).toHaveCSS('outline-style', 'none');
    }

    // Away and back with the keys: now the outline says where the person is, and the list does not cut it off.
    await page.keyboard.press('Tab');
    await page.keyboard.press('Shift+Tab');
    await expect(row).toBeFocused();
    await expect(row).toHaveCSS('outline-style', 'solid');
    await expect(row).toHaveCSS('outline-offset', '-2px');
});

test('a text field keeps its outline after a click', async ({ yak, page }) => {
    await yak.open('thread/working');
    const field = await page.evaluateHandle(() => {
        const input = document.createElement('input');
        document.querySelector('[data-testid="thread-list-panel"]')!.prepend(input);

        return input;
    });
    await field.click();
    await page.keyboard.press('a');

    expect(await field.evaluate((input) => getComputedStyle(input).outlineStyle)).toBe('solid');
});
