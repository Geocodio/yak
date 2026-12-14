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
