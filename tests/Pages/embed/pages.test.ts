import { expect, test } from '../support/yak.ts';
import { runInApp, sentToApp } from './helpers.ts';

test.beforeEach(async ({ page }) => runInApp(page));

test('shows the deployments pages without the app chrome and keeps the visit inside the embed', async ({ yak, page }) => {
    yak.serve('embed/deployment');
    await yak.open('embed/deployments');
    const row = page.getByTestId('deployment-row-branch01');

    await expect(row).toBeVisible();
    for (const hidden of ['app-shell', 'mobile-nav-toggle', 'thread-sidebar']) {
        await expect(page.getByTestId(hidden)).toHaveCount(0);
    }
    await expect.poll(() => sentToApp(page, 'ready')).toEqual([{ v: 1, type: 'ready', url: '/app/embed/deployments', title: 'Deployments' }]);

    await row.locator('a[href^="/app/embed/deployments/"]').click();

    await expect(page).toHaveURL(/\/app\/embed\/deployments\/branch01$/);
    await expect(page.getByTestId('embed-toolbar')).toBeVisible();
    await expect(page.getByTestId('rebuild-deployment')).toHaveCount(0);
    await expect(page.getByTestId('destroy-deployment')).toHaveCount(0);
});

test('shows the PR review pages without the app chrome and posts link for a thread', async ({ yak, page }) => {
    yak.serve('embed/pr-review');
    await yak.open('embed/pr-reviews');

    await expect(page.getByTestId('pr-review-tabs')).toBeVisible();
    for (const hidden of ['app-shell', 'mobile-nav-toggle']) {
        await expect(page.getByTestId(hidden)).toHaveCount(0);
    }

    await page.locator('[data-testid^="pr-review-comment-"] a').first().click();

    await expect(page).toHaveURL(/\/app\/embed\/pr-reviews\/acme\/app\/17$/);
    await expect(page.getByTestId('review-subline')).toBeAttached();
    await expect(page.getByTestId('rerun-review')).toHaveCount(0);
    await expect(page.getByTestId('app-shell')).toHaveCount(0);

    await page.getByTestId('review-side-panel').locator('a[href*="/threads/"]').click();

    await expect.poll(() => sentToApp(page, 'link').then((all) => all.map(({ url }) => new URL(url).pathname))).toEqual(['/threads/thread01']);
    expect(new URL(page.url()).pathname).toBe('/app/embed/pr-reviews/acme/app/17');
});

test('posts link for a plain anchor to another Yak page and leaves the other anchors alone', async ({ yak, page }) => {
    await yak.open('embed/deployments');
    await expect(page.getByTestId('embed-toolbar')).toBeVisible();
    await page.evaluate(() => {
        document.body.insertAdjacentHTML('beforeend', '<a id="x-settings" href="/settings">s</a><a id="x-blank" target="_blank" href="/settings" onclick="event.preventDefault()">b</a><a id="x-embed" href="/app/embed/deployments?status=all" onclick="event.preventDefault()">e</a>');
    });

    await page.locator('#x-blank').click();
    await page.locator('#x-embed').click();
    await page.locator('#x-settings').click();

    await expect.poll(() => sentToApp(page, 'link').then((all) => all.map(({ url }) => new URL(url).pathname))).toEqual(['/settings']);
    expect(new URL(page.url()).pathname).toBe('/app/embed/deployments');
});
