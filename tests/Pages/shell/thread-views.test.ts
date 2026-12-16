import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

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
    await page.getByTestId('thread-filter-everyone').click();
    await expect(page.getByTestId('thread-row-linear01')).toBeVisible();
}

test('a working thread has the working state icon, and a quiet one does not', async ({ yak, page }) => {
    await openWithViews(yak, page);

    await expect(page.getByTestId('thread-row-linear01').getByRole('img', { name: 'Working' })).toBeVisible();
    await expect(page.getByTestId('thread-row-slack001').getByRole('img', { name: 'Working' })).toHaveCount(0);
});

test('the filter menu lists the repositories of the tab, marks the working one, and narrows the list', async ({ yak, page }) => {
    await openWithViews(yak, page, []);

    await page.getByTestId('thread-filter-menu-button').click();
    await expect(page.getByTestId('thread-filter-repo-acme/docs-count')).toHaveText('1');
    await expect(page.getByTestId('thread-filter-repo-acme/docs-working')).toBeVisible();
    await expect(page.getByTestId('thread-filter-repo-acme/app-working')).toHaveCount(0);
    await page.getByTestId('thread-filter-repo-acme/docs').click();
    await page.keyboard.press('Escape');

    await expect(page.getByTestId('thread-filter-chips')).toContainText('acme/docs');
    await expect(page.getByTestId('thread-row-linear01')).toBeVisible();
    await expect(page.getByTestId('thread-row-slack001')).toHaveCount(0);
});

test('a saved view shows its filters, and a second click clears them', async ({ yak, page }) => {
    await openWithViews(yak, page);
    const pick = page.getByTestId('thread-view-pick-2');

    await pick.click();

    await expect(pick).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByTestId('thread-filter-chips')).toContainText('Slack');
    await expect(page.getByTestId('thread-row-linear01')).toHaveCount(0);

    await pick.click();

    await expect(pick).toHaveAttribute('aria-pressed', 'false');
    await expect(page.getByTestId('thread-filter-chips')).toHaveCount(0);
    await expect(page.getByTestId('thread-row-linear01')).toBeVisible();
});

test('a picked filter saves as a shared view under a name', async ({ yak, page }) => {
    await openWithViews(yak, page, []);
    yak.answer('POST', '/threads/views', () => {});
    await page.getByTestId('thread-filter-menu-button').click();
    await page.getByTestId('thread-filter-repo-acme/docs').click();
    await page.keyboard.press('Escape');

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

    await page.getByTestId('thread-view-menu-2').click();
    await expect(page.getByRole('menu')).toContainText('Shared with the team');
    await expect(page.getByTestId('thread-view-share-2')).toHaveCount(0);
    await page.getByTestId('thread-view-delete-2').click();

    await expect(page.getByRole('alertdialog')).toContainText('It goes away for everyone');
    await page.getByTestId('thread-view-delete-confirm').click();
    await yak.waitForSent('DELETE', '/threads/views/2');
});

test('a teammate view can be hidden, and the save dialog lists it to show again', async ({ yak, page }) => {
    await openWithViews(yak, page, [mineView, { ...teamView, isHidden: true }]);
    yak.answer('POST', '/threads/views/2/hidden', () => {});

    await expect(page.getByTestId('thread-view-2')).toHaveCount(0);
    await page.getByTestId('thread-view-new').click();
    await expect(page.getByTestId('thread-views-hidden')).toContainText('Slack asks');
    await page.getByTestId('thread-view-unhide-2').click();

    await yak.waitForSent('POST', '/threads/views/2/hidden');
});

test('my own view offers to share it, and has no hide', async ({ yak, page }) => {
    await openWithViews(yak, page);

    await page.getByTestId('thread-view-menu-1').click();

    await expect(page.getByRole('menu')).toContainText('Only you see this');
    await expect(page.getByTestId('thread-view-share-1')).toContainText('Share with the team');
    await expect(page.getByTestId('thread-view-hide-1')).toHaveCount(0);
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

    await page.getByTestId('thread-view-new').click();
    await page.getByTestId('thread-view-name').fill('Docs');
    await page.getByTestId('thread-view-name').press('Enter');
    await page.getByTestId('thread-view-name').press('Enter');
    await yak.waitForSent('POST', '/threads/views');
    release();

    await expect(page.getByTestId('thread-view-name')).toHaveCount(0);
    expect(yak.sentTo('POST', '/threads/views')).toHaveLength(1);
});

test('every tab fits beside a picked filter at the narrowest sidebar', async ({ yak, page }) => {
    await openWithViews(yak, page, [mineView]);
    await page.getByTestId('thread-view-pick-' + mineView.id).click();

    const group = await page.getByRole('group', { name: 'Thread filter' }).boundingBox();
    const closed = await page.getByTestId('thread-filter-closed').boundingBox();
    expect(closed!.x + closed!.width).toBeLessThanOrEqual(group!.x + group!.width);
});
