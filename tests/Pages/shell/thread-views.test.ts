import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';
import { closeViewMenu, openThreadFilter, pickThreadFilter, pickThreadView } from './helpers.ts';

type Json = any; // eslint-disable-line @typescript-eslint/no-explicit-any
type Yak = Parameters<Parameters<typeof test>[2]>[0]['yak'];

const mineView = { id: 1, name: 'App work', filter: 'everyone', sources: [], starters: [], repos: ['acme/app'], isShared: false, isMine: true, ownerName: 'Jane Doe', isHidden: false };
const teamView = { id: 2, name: 'Slack asks', filter: 'everyone', sources: ['slack'], starters: [], repos: [], isShared: true, isMine: false, ownerName: 'Priya Shah', isHidden: false };

/** Opens the start page with an Everyone list that has two repositories, one working row, and the given saved views. */
async function openWithViews(yak: Yak, page: Page, views: Json[] = [mineView, teamView]) {
    const saved = await yak.open('threads/new');
    const everyone = saved.answers!['/threads/list?filter=everyone'];
    const threads = everyone.threads.map((row: Json) => (row.id === 'linear01' ? { ...row, repo: 'acme/docs', status: 'running', viewerState: 'working' } : row));
    const list = {
        ...everyone,
        threads,
        views,
        facets: { ...everyone.facets, repos: [{ key: 'acme/app', count: threads.length - 1, workingCount: 0 }, { key: 'acme/docs', count: 1, workingCount: 1 }] },
    };
    const picked = (query: Record<string, string>, prefix: string) => Object.entries(query).filter(([key]) => key.startsWith(prefix)).map(([, value]) => value);

    yak.answer('GET', '/threads/list', ({ query }) => {
        const repos = picked(query, 'repos');
        const sources = picked(query, 'sources');

        return {
            json: {
                ...list,
                threads: list.threads.filter((row: Json) => (repos.length === 0 || repos.includes(row.repo)) && (sources.length === 0 || sources.includes(row.source.key))),
            },
        };
    });
    await pickThreadView(page, 'everyone');
    await expect(page.getByTestId('thread-row-linear01')).toBeVisible();
}

test('a working thread has the working state icon, and a quiet one does not', async ({ yak, page }) => {
    await openWithViews(yak, page);

    await expect(page.getByTestId('thread-row-linear01').getByRole('img', { name: 'Working' })).toBeVisible();
    await expect(page.getByTestId('thread-row-slack001').getByRole('img', { name: 'Working' })).toHaveCount(0);
});

const title = (page: Page) => page.getByTestId('thread-view-menu');

test('the filter menu lists the repositories of the tab with their counts, marks the working one, and narrows the list', async ({ yak, page }) => {
    await openWithViews(yak, page, []);

    await openThreadFilter(page, 'repo');
    await expect(page.getByTestId('thread-filter-repo-acme/docs-count')).toHaveText('1');
    await expect(page.getByTestId('thread-filter-repo-acme/docs-working')).toBeVisible();
    await expect(page.getByTestId('thread-filter-repo-acme/app-working')).toHaveCount(0);
    await page.getByTestId('thread-filter-repo-acme/docs').click();
    await closeViewMenu(page);

    await expect(page.getByTestId('thread-view-menu-filters')).toContainText('acme/docs');
    await expect(page.getByTestId('thread-row-linear01')).toBeVisible();
    await expect(page.getByTestId('thread-row-slack001')).toHaveCount(0);
});

test('a filter the page applies by itself narrows the rows it has, and asks the server for nothing', async ({ yak, page }) => {
    await openWithViews(yak, page, []);
    const before = yak.sentTo('GET', '/threads/list').length;

    await pickThreadFilter(page, 'states', 'working');

    await expect(page.getByTestId('thread-row-linear01')).toBeVisible();
    await expect(page.getByTestId('thread-row-slack001')).toHaveCount(0);
    await expect(page.getByTestId('thread-view-menu-filters')).toContainText('Working');
    expect(yak.sentTo('GET', '/threads/list')).toHaveLength(before);
});

test('two levels of groups show at once, and the choice is saved on the account', async ({ yak, page }) => {
    await openWithViews(yak, page, []);

    await title(page).click();
    await page.getByTestId('view-group').click();
    await page.getByTestId('view-group-repo').click();
    await page.getByTestId('view-subgroup-state').click();
    await closeViewMenu(page);

    const docs = page.getByRole('region', { name: 'acme/docs' });
    await expect(docs.getByTestId('thread-part-in_progress').getByTestId('thread-row-linear01')).toBeVisible();
    expect(yak.sentTo('PATCH', '/settings/thread-list').map(({ body }) => body)).toEqual([{ grouping: 'repo', subgroup: null }, { grouping: 'repo', subgroup: 'state' }]);
});

test('a row shows the details that the person picks, and leaves out the ones they hide', async ({ yak, page }) => {
    await openWithViews(yak, page, []);
    await expect(page.getByTestId('thread-state-line-slack001')).toBeVisible();
    await expect(page.getByTestId('thread-source-slack001')).toHaveCount(0);

    await title(page).click();
    await page.getByTestId('view-details').click();
    await page.getByTestId('view-detail-source').click();
    await expect(page.getByTestId('thread-source-slack001')).toBeVisible();
    await page.getByTestId('view-detail-status').click();
    await expect(page.getByTestId('thread-state-line-slack001')).toHaveCount(0);

    expect(yak.sentTo('PATCH', '/settings/thread-list').map(({ body }) => body)).toEqual([{ details: ['status', 'pull_request', 'starter', 'source'] }, { details: ['pull_request', 'starter', 'source'] }]);
});

test('a saved view takes the title and its filters, and Mine leaves it', async ({ yak, page }) => {
    await openWithViews(yak, page);

    await pickThreadView(page, 'thread-view-pick-2');

    await expect(title(page)).toHaveText('Slack asks');
    await expect(page.getByTestId('thread-view-menu-filters')).toContainText('Slack');
    await expect(page.getByTestId('thread-row-linear01')).toHaveCount(0);

    await pickThreadView(page, 'everyone');

    await expect(title(page)).toHaveText('Everyone');
    await expect(page.getByTestId('thread-view-menu-filters')).toHaveCount(0);
    await expect(page.getByTestId('thread-row-linear01')).toBeVisible();
});

test('the name of a view stays whole beside long filters', async ({ yak, page }) => {
    await openWithViews(yak, page, [{ ...mineView, name: 'Broken checks', repos: ['acme/app', 'acme/a-repository-with-a-long-name'] }]);
    await pickThreadView(page, 'thread-view-pick-1');

    const name = title(page).getByText('Broken checks');
    await expect(name).toBeVisible();
    // The text's own width against its box, unrounded: a fraction too little already draws an ellipsis.
    const missing = await name.evaluate((element) => {
        const range = document.createRange();
        range.selectNodeContents(element);

        return range.getBoundingClientRect().width - element.getBoundingClientRect().width;
    });
    expect(missing).toBeLessThanOrEqual(0.01);
});

test('a long view name keeps its width while the menu is open', async ({ yak, page }) => {
    await openWithViews(yak, page, [{ ...mineView, name: 'Everything the platform team still has to look at', repos: [], sources: [] }]);
    await pickThreadView(page, 'thread-view-pick-1');
    const width = () => title(page).evaluate((element) => element.getBoundingClientRect().width);
    const closed = await width();

    await title(page).click();
    await expect(page.getByTestId('thread-view-menu-menu')).toBeVisible();

    expect(await width()).toBe(closed);
});

test('a saved view of another tab comes back with that tab after a reload', async ({ yak, page }) => {
    await openWithViews(yak, page);
    yak.props.threadList!.views = [mineView, teamView] as never;
    await pickThreadView(page, 'thread-view-pick-2');

    await page.reload();

    await expect(title(page)).toHaveText('Slack asks');
    await expect(page.getByTestId('thread-row-slack001')).toBeVisible();
    expect(yak.sentTo('GET', '/threads/list').at(-1)!.query.filter).toBe('everyone');
});

test('a change in a view marks it as edited, leaves the account alone, and updates the view on request', async ({ yak, page }) => {
    await openWithViews(yak, page, [{ ...mineView, grouping: 'state', options: {} }]);
    yak.answer('PATCH', '/threads/views/1', () => {});
    await pickThreadView(page, 'thread-view-pick-1');
    await expect(title(page)).toHaveText('App work');

    await title(page).click();
    await page.getByTestId('view-sort').click();
    await page.getByTestId('view-sort-title').click();
    await expect(title(page)).toHaveText('App workedited');
    await page.getByTestId('thread-view-update').click();

    expect((await yak.waitForSent('PATCH', '/threads/views/1')).body).toMatchObject({ grouping: 'state', repos: ['acme/app'], options: { order: 'title' } });
    expect(yak.sentTo('PATCH', '/settings/thread-list')).toHaveLength(0);
});

test('a picked filter saves as a shared view under a name', async ({ yak, page }) => {
    await openWithViews(yak, page, []);
    yak.answer('POST', '/threads/views', () => {});
    await pickThreadFilter(page, 'repo', 'acme/docs');

    await title(page).click();
    await page.getByTestId('thread-view-new').click();
    await page.getByTestId('thread-view-name').fill('Docs');
    await page.getByTestId('thread-view-share').click();
    await page.getByTestId('thread-view-save').click();

    const sent = await yak.waitForSent('POST', '/threads/views');
    expect(sent.body).toMatchObject({ name: 'Docs', filter: 'everyone', repos: ['acme/docs'], is_shared: true });
});

test('the menu of a shared view says that a change is for everyone, and delete asks first', async ({ yak, page }) => {
    await openWithViews(yak, page);
    yak.answer('DELETE', '/threads/views/2', () => {});
    await pickThreadView(page, 'thread-view-pick-2');

    await title(page).click();
    await page.getByTestId('thread-view-manage').click();
    await expect(page.getByTestId('thread-view-manage-menu')).toContainText('Shared with the team');
    await expect(page.getByTestId('thread-view-share')).toHaveCount(0);
    await page.getByTestId('thread-view-delete').click();

    await expect(page.getByRole('alertdialog')).toContainText('It goes away for everyone');
    await page.getByTestId('thread-view-delete-confirm').click();
    await yak.waitForSent('DELETE', '/threads/views/2');
    await expect(title(page)).toHaveText('Everyone');
});

test('a teammate view can be hidden, and the save dialog lists it to show again', async ({ yak, page }) => {
    await openWithViews(yak, page, [mineView, { ...teamView, isHidden: true }]);
    yak.answer('POST', '/threads/views/2/hidden', () => {});

    await title(page).click();
    await expect(page.getByTestId('thread-view-pick-1')).toBeVisible();
    await expect(page.getByTestId('thread-view-pick-2')).toHaveCount(0);
    await page.getByTestId('thread-view-new').click();
    await expect(page.getByTestId('thread-views-hidden')).toContainText('Slack asks');
    await page.getByTestId('thread-view-unhide-2').click();

    await yak.waitForSent('POST', '/threads/views/2/hidden');
});

test('my own view offers to share it, and has no hide', async ({ yak, page }) => {
    await openWithViews(yak, page);
    await pickThreadView(page, 'thread-view-pick-1');

    await title(page).click();
    await page.getByTestId('thread-view-manage').click();

    await expect(page.getByTestId('thread-view-manage-menu')).toContainText('Only you see this');
    await expect(page.getByTestId('thread-view-share')).toContainText('Share with the team');
    await expect(page.getByTestId('thread-view-hide')).toHaveCount(0);
});

test('a second Enter while the view is saving sends it once', async ({ yak, page }) => {
    await openWithViews(yak, page, [mineView]);
    let release = () => {};
    const held = new Promise<void>((resolve) => {
        release = resolve;
    });
    yak.answer('POST', '/threads/views', async () => {
        await held;
    });

    await title(page).click();
    await page.getByTestId('thread-view-new').click();
    await page.getByTestId('thread-view-name').fill('Docs');
    await page.getByTestId('thread-view-name').press('Enter');
    await page.getByTestId('thread-view-name').press('Enter');
    await yak.waitForSent('POST', '/threads/views');
    release();

    await expect(page.getByTestId('thread-view-name')).toHaveCount(0);
    expect(yak.sentTo('POST', '/threads/views')).toHaveLength(1);
});

test('the keyboard opens a submenu to the right and comes back', async ({ yak, page }) => {
    await openWithViews(yak, page, []);

    await title(page).press('Enter');
    await page.getByTestId('view-group').focus();
    await page.keyboard.press('ArrowRight');
    await expect(page.getByTestId('view-group-menu')).toBeVisible();
    // Polled, as the menus grow to their full size while they open.
    await expect
        .poll(async () => {
            const [menu, submenu] = await Promise.all([page.getByTestId('thread-view-menu-menu').boundingBox(), page.getByTestId('view-group-menu').boundingBox()]);

            return submenu!.x - (menu!.x + menu!.width);
        })
        .toBeGreaterThanOrEqual(0);

    await page.keyboard.press('ArrowLeft');
    await expect(page.getByTestId('view-group-menu')).toHaveCount(0);
    await expect(page.getByTestId('view-group')).toBeFocused();
});
