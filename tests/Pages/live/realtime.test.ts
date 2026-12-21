import { expect, test } from '../support/yak.ts';
import { openTeam } from './helpers.ts';

test('leaves the presence channel when another thread opens', async ({ yak, page }) => {
    await openTeam(yak);
    yak.serve('thread/live/other');
    await expect.poll(() => yak.live.hasSubscriber('presence-thread-presence.thread01')).toBe(true);
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

    await page.getByTestId('thread-row-thread02').click();

    await expect(page).toHaveURL(/\/threads\/thread02$/);
    await expect.poll(() => yak.live.hasSubscriber('presence-thread-presence.thread02')).toBe(true);
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread02')).toBe(true);
    await expect.poll(() => yak.live.hasSubscriber('presence-thread-presence.thread01')).toBe(false);
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(false);
});

test('shows a thread once its history has loaded, and a thread seen before at once', async ({ yak, page }) => {
    await openTeam(yak);
    yak.serve('thread/live/other');
    const conversation = page.getByTestId('thread-conversation-scroller');
    await expect(conversation.getByTestId('thread-message').getByText('Rename the Won column')).toBeVisible();

    let release = (): void => {};
    const held = new Promise<void>((resolve) => (release = resolve));
    yak.answer('GET', '/threads/thread02/events', async () => {
        await held;
    });
    await page.getByTestId('thread-row-thread02').click();

    await expect(page.getByTestId('thread-conversation-loading')).toBeVisible();
    await expect(conversation.getByTestId('thread-message').getByText('Fix the login redirect')).toBeHidden();
    await expect(conversation.getByTestId('thread-message').getByText('Rename the Won column')).toBeHidden();

    release();

    await expect(conversation.getByTestId('thread-message').getByText('Fix the login redirect')).toBeVisible();
    await expect(page.getByTestId('thread-conversation-loading')).toHaveCount(0);

    // The way back: the first thread shows what this tab already saw of it while it asks for what is new.
    yak.answer('GET', '/threads/thread01/events', () => new Promise(() => {}));
    await page.getByTestId('thread-row-thread01').click();

    await expect(conversation.getByTestId('thread-message').getByText('Rename the Won column')).toBeVisible();
    await expect(page.getByTestId('thread-conversation-loading')).toHaveCount(0);
});
