import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';
import { phone } from '../phone/helpers.ts';

/* The bar at the top of the window shows that the page a person asked for still loads, and goes when it is there. */

const bar = (page: Page) => page.locator('#nprogress .bar');

/** The server holds its answer for the page until the returned function is called. */
function hold(yak: Yak, path: string): () => void {
    let answer = (): void => {};
    const held = new Promise<undefined>((resolve) => (answer = () => resolve(undefined)));
    yak.answer('GET', path, () => held);

    return answer;
}

/** The tab bar of a phone loads Reviews ahead. Automations is a page that nothing loads ahead. */
async function openChangelog(yak: Yak): Promise<void> {
    await yak.page.addInitScript(() => {
        const finished: string[] = [];
        Object.assign(window, { finished });
        document.addEventListener('inertia:finish', (event) => finished.push((event as CustomEvent<{ visit: { url: URL } }>).detail.visit.url.pathname));
    });
    yak.serve('shell/automations');
    yak.serve('reviews/list');
    await yak.open('changelog');
    await yak.waitForSent('GET', '/reviews');
    // Time moves only when a test moves it, so a request can end before the bar would start.
    await yak.page.clock.pauseAt(await yak.page.evaluate(() => Date.now() + 1_000));
}

/** Lets the server answer, and waits until the page has dealt with the answer. */
async function finish(page: Page, path: string, answer: () => void): Promise<void> {
    answer();
    await expect.poll(() => page.evaluate(() => (window as unknown as { finished: string[] }).finished)).toContain(path);
}

const automations = (page: Page) => page.getByTestId('app-content').locator('a[href="/automations"]').first();

test.use(phone);

test('a slow change of page shows the bar after a moment, and ends it when the page is there', async ({ yak, page }) => {
    await openChangelog(yak);
    const answer = hold(yak, '/automations');
    await automations(page).click();
    await yak.waitForSent('GET', '/automations');
    await page.clock.runFor(50);
    await expect(bar(page)).toHaveCount(0);

    await page.clock.runFor(100);
    await expect(bar(page)).toBeVisible();

    await finish(page, '/automations', answer);
    await expect(page).toHaveURL(/\/automations$/);
    await page.clock.runFor(1_000);
    await expect(bar(page)).toHaveCount(0);
});

test('a fast change of page never shows the bar', async ({ yak, page }) => {
    await openChangelog(yak);
    await automations(page).click();
    await finish(page, '/automations', () => {});
    await expect(page).toHaveURL(/\/automations$/);

    await page.clock.runFor(1_000);
    await expect(bar(page)).toHaveCount(0);
});

test('the bar ends with the page, also when a page loaded ahead arrived before the bar started', async ({ yak, page }) => {
    const answerReviews = hold(yak, '/reviews');
    await openChangelog(yak);
    const answer = hold(yak, '/automations');
    await automations(page).click();
    await yak.waitForSent('GET', '/automations');
    await finish(page, '/reviews', answerReviews);

    await page.clock.runFor(200);
    await expect(bar(page)).toBeAttached();

    await finish(page, '/automations', answer);
    await expect(page).toHaveURL(/\/automations$/);
    await page.clock.runFor(1_000);
    await expect(bar(page)).toHaveCount(0);
});

test('a tap on a tab whose page already loads ahead shows the bar until that page is there', async ({ yak, page }) => {
    const answer = hold(yak, '/reviews');
    await openChangelog(yak);
    await page.getByTestId('mobile-tab-reviews').click();

    await page.clock.runFor(200);
    await expect(bar(page)).toBeVisible();
    expect(yak.sentTo('GET', '/reviews')).toHaveLength(1);

    await finish(page, '/reviews', answer);
    await expect(page).toHaveURL(/\/reviews$/);
    await page.clock.runFor(1_000);
    await expect(bar(page)).toHaveCount(0);
});

test('a tap on a tab whose page is already loaded ahead shows no bar', async ({ yak, page }) => {
    await openChangelog(yak);
    await finish(page, '/reviews', () => {});
    await page.getByTestId('mobile-tab-reviews').click();
    await expect(page).toHaveURL(/\/reviews$/);

    await page.clock.runFor(1_000);
    await expect(bar(page)).toHaveCount(0);
    expect(yak.sentTo('GET', '/reviews')).toHaveLength(1);
});
