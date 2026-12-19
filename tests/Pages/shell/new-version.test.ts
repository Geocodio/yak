import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';

const latest = { title: 'Yak tells you when it has been updated', url: '/changelog' };

/**
 * Opens a thread and lets its next reload of the props meet a new version of Yak, as after a deploy: the server answers
 * that one reload with 409 and the new version. The full page load after it gets the page as before.
 */
async function deployUnderTheOpenPage(yak: Yak, latestAnswer: Parameters<Yak['answer']>[2] = { json: latest }): Promise<void> {
    await yak.open('thread/cards/ready-for-pull-request');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    let hasAnswered = false;
    yak.answer('GET', '/threads/thread01', () => {
        if (!hasAnswered) {
            hasAnswered = true;

            return { status: 409, headers: { 'x-inertia-location': 'http://yak.test/threads/thread01', 'x-inertia-version': 'new-version' } };
        }

        return undefined;
    });
    yak.answer('GET', '/changelog/latest', latestAnswer);
    yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'after-deploy' });
}

const card = (page: Page) => page.getByTestId('new-version-card');

test('the card says a new version is ready, folds into the pill, and the pill reloads the page', async ({ yak, page }) => {
    await deployUnderTheOpenPage(yak);

    await expect(card(page)).toContainText('A new version of Yak is ready');
    await expect(card(page)).toContainText("This page won't update until you reload.");
    await expect(page.getByTestId('new-version-latest')).toContainText(latest.title);
    await expect(page.getByTestId('new-version-latest').getByRole('link', { name: "See what's new" })).toHaveAttribute('href', '/changelog');
    await expect(page.getByTestId('new-version-reload')).toBeFocused();

    await page.getByTestId('new-version-later').click();
    await expect(card(page)).toHaveCount(0);
    await expect(page.getByTestId('new-version-pill')).toContainText('New version ready');

    const loaded = page.waitForEvent('load');
    await page.getByTestId('new-version-pill').click();
    await loaded;
    await expect(page.getByTestId('new-version')).toHaveAttribute('data-state', 'none');
});

test('the card leaves out the New line when the latest entry cannot be fetched', async ({ yak, page }) => {
    await deployUnderTheOpenPage(yak, { status: 500, json: { message: 'Server Error' } });

    await expect(card(page)).toContainText('A new version of Yak is ready');
    await expect(page.getByTestId('new-version-latest')).toHaveCount(0);
});

test('after Reload the page says once that it is on the latest version', async ({ yak, page }) => {
    await deployUnderTheOpenPage(yak);
    await expect(card(page)).toBeVisible();

    const loaded = page.waitForEvent('load');
    await page.getByTestId('new-version-reload').click();
    await loaded;
    await expect(page.getByText('You are on the latest version')).toBeVisible();

    await page.reload();
    await expect(page.getByTestId('thread-presence').or(page.getByTestId('app-shell')).first()).toBeVisible();
    await expect(page.getByText('You are on the latest version')).toHaveCount(0);
});

test('a page that is left with the card on reloads by itself', async ({ yak, page }) => {
    await deployUnderTheOpenPage(yak);
    await expect(card(page)).toBeVisible();

    const loaded = page.waitForEvent('load');
    await page.evaluate(() => {
        Object.defineProperty(document, 'visibilityState', { value: 'hidden', configurable: true });
        document.dispatchEvent(new Event('visibilitychange'));
    });
    await loaded;
    await expect(page.getByTestId('new-version')).toHaveAttribute('data-state', 'none');
});

test('on a phone the card arrives at the top without taking the focus', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await deployUnderTheOpenPage(yak);

    await expect(card(page)).toBeVisible();
    await expect(page.getByTestId('new-version-reload')).not.toBeFocused();
    expect((await card(page).boundingBox())?.y).toBeLessThan(100);
});
