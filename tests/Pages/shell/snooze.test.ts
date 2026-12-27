import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';
import { openPalette } from './helpers.ts';

type Yak = Parameters<Parameters<typeof test>[2]>[0]['yak'];

/** The server keeps the snooze of the open thread, and its list has the thread in the matching place. */
async function openThread(yak: Yak, snoozedUntil?: string) {
    const saved = await yak.open('thread/working', (props) => {
        props.thread.snoozedUntil = snoozedUntil;
    });
    yak.answer('POST', '/threads/thread01/snooze', ({ body }) => {
        yak.props.thread.snoozedUntil = body.until;
    });
    yak.answer('DELETE', '/threads/thread01/snooze', () => {
        delete yak.props.thread.snoozedUntil;
    });

    return new Date(saved.savedAt);
}

/** Nine in the morning so many days after the saved page, on the clock of the browser. */
const nineIn = (page: Page, now: Date, days: number) => page.evaluate(([time, count]) => {
    const date = new Date(time);

    return new Date(date.getFullYear(), date.getMonth(), date.getDate() + count, 9).toISOString();
}, [now.getTime(), days] as const);

test('typed days snooze the thread, the thread says so, and Wake now ends it', async ({ yak, page }) => {
    const now = await openThread(yak);
    await expect(page.getByTestId('thread-snoozed')).toHaveCount(0);

    await page.getByTestId('thread-snooze').click();
    await expect(page.getByTestId('snooze-text')).toBeFocused();
    await page.getByTestId('snooze-text').fill('when it rains');
    await expect(page.getByTestId('snooze-problem')).toContainText('No time in that');
    await page.getByTestId('snooze-text').fill('yesterday');
    await expect(page.getByTestId('snooze-problem')).toContainText('Pick a later time');
    await page.keyboard.press('Enter');
    await page.getByTestId('snooze-text').fill('3 days');
    await page.keyboard.press('Enter');

    await expect(page.getByTestId('thread-snoozed')).toContainText('Snoozed until');
    await expect(page.getByTestId('snooze-popup')).toHaveCount(0);
    expect(yak.sentTo('POST', '/threads/thread01/snooze').map(({ body }) => body.until)).toEqual([await nineIn(page, now, 3)]);

    await page.getByTestId('thread-wake').click();
    await expect(page.getByTestId('thread-snoozed')).toHaveCount(0);
});

test('a typed hour snoozes for an hour, and the thread says the time', async ({ yak, page }) => {
    await openThread(yak);
    // Midday, so an hour later is still today.
    await page.clock.setFixedTime(await page.evaluate(() => new Date().setHours(12, 0, 0, 0)));

    await page.getByTestId('thread-snooze').click();
    await page.getByTestId('snooze-text').fill('1hr');
    await expect(page.getByTestId('snooze-typed')).toContainText('1:00 PM');
    const until = await page.evaluate(() => new Date(Date.now() + 3_600_000).toISOString());
    await page.keyboard.press('Enter');

    await expect(page.getByTestId('thread-snoozed')).toContainText('Snoozed until 1:00 PM');
    expect(yak.sentTo('POST', '/threads/thread01/snooze').map(({ body }) => body.until)).toEqual([until]);
});

test('the arrow keys pick one of the usual days, and Undo takes the snooze back', async ({ yak, page }) => {
    await openThread(yak);

    await page.getByTestId('thread-snooze').click();
    await page.getByTestId('snooze-text').press('ArrowDown');
    await expect(page.getByRole('option', { selected: true })).toHaveCount(1);
    await expect(page.getByTestId('snooze-tomorrow')).toHaveAttribute('aria-selected', 'false');
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('thread-snoozed')).toBeVisible();

    await page.getByRole('button', { name: 'Undo' }).click();
    await yak.waitForSent('DELETE', '/threads/thread01/snooze');
    await expect(page.getByTestId('thread-snoozed')).toHaveCount(0);
});

test('a day from the calendar snoozes, and one that has passed cannot', async ({ yak, page }) => {
    const now = await openThread(yak);
    const until = await nineIn(page, now, 10);

    await page.getByTestId('thread-snooze').click();
    await page.getByTestId('snooze-pick-day').click();
    await page.getByTestId('snooze-date').fill('2020-01-01');
    await expect(page.getByRole('alert').filter({ hasText: 'Pick a later time' })).toBeVisible();
    await expect(page.getByTestId('snooze-day')).toBeDisabled();
    await page.getByTestId('snooze-date').fill(until.slice(0, 10));
    await page.getByTestId('snooze-day').click();

    expect((await yak.waitForSent('POST', '/threads/thread01/snooze')).body.until).toBe(until);
});

test('a save that fails keeps the menu open to try again', async ({ yak, page }) => {
    await openThread(yak);
    yak.answer('POST', '/threads/thread01/snooze', { status: 500, json: {} });

    await page.getByTestId('thread-snooze').click();
    await page.getByTestId('snooze-tomorrow').click();
    await yak.waitForSent('POST', '/threads/thread01/snooze');

    await expect(page.getByTestId('snooze-tomorrow')).toBeEnabled();
    await expect(page.getByTestId('thread-snoozed')).toHaveCount(0);
});

test('the command palette snoozes until a typed day', async ({ yak, page }) => {
    const now = await openThread(yak);

    await openPalette(page);
    await page.getByTestId('app-palette').fill('snooze thread');
    await page.keyboard.press('Enter');
    await page.getByTestId('app-palette').fill('5 days');
    await expect(page.getByTestId('palette-action-thread-snooze-typed')).toBeVisible();
    await page.keyboard.press('Enter');

    expect((await yak.waitForSent('POST', '/threads/thread01/snooze')).body.until).toBe(await nineIn(page, now, 5));
});

test('a row goes to the folded Snoozed group at the bottom, and wakes from there', async ({ yak, page }) => {
    const saved = await yak.open('threads/new');
    const list = saved.props.threadList;
    const row = list.threads.find((candidate: { id: string }) => candidate.id === 'unread01');
    yak.answer('GET', '/threads/list', () => ({ json: list }));
    yak.answer('POST', '/threads/unread01/snooze', ({ body }) => {
        list.threads = list.threads.filter((candidate: { id: string }) => candidate.id !== 'unread01');
        list.snoozed = [{ ...row, snoozedUntil: body.until }];
    });
    yak.answer('DELETE', '/threads/unread01/snooze', () => {
        list.threads = [row, ...list.threads];
        delete list.snoozed;
    });

    await expect(page.getByTestId('thread-group-snoozed')).toHaveCount(0);
    await page.getByTestId('thread-row-unread01').hover();
    await page.getByTestId('thread-snooze-unread01').click();
    await page.getByTestId('snooze-next-week').click();

    const group = page.getByTestId('thread-group-snoozed');
    await expect(group.getByTestId('thread-group-count')).toHaveText('1');
    await expect(page.getByTestId('thread-row-unread01')).toHaveCount(0);
    await expect(page.locator('[data-testid^="thread-group-"][aria-label]').last()).toHaveAttribute('aria-label', 'Snoozed');

    await page.getByTestId('thread-group-toggle-snoozed').click();
    await expect(page.getByTestId('thread-snoozed-until-unread01')).toContainText('Until ');
    expect((await yak.waitForSent('PATCH', '/settings/thread-list')).body.collapsed).toContain('open:snoozed');

    await page.getByTestId('thread-row-unread01').hover();
    await page.getByTestId('thread-wake-unread01').click();
    await expect(group).toHaveCount(0);
    await expect(page.getByTestId('thread-row-unread01')).toBeVisible();
});

test('a turn that ends in the open snoozed thread is marked as seen', async ({ yak, page }) => {
    await yak.open('thread/working', (props) => {
        const list = props.threadList!;
        const row = list.threads.find(({ id }) => id === 'thread01')!;
        list.threads = list.threads.filter(({ id }) => id !== 'thread01');
        list.snoozed = [{ ...row, isUnread: true, snoozedUntil: '2030-01-01T09:00:00Z' }];
        yak.answer('GET', '/threads/list', () => ({ json: list }));
    });
    await yak.waitForSent('POST', '/threads/thread01/seen');
    await page.evaluate(() => window.dispatchEvent(new Event('yak:thread-list-refresh')));

    // The first post says that the page opened; the one for the unread row does not.
    await expect.poll(() => yak.sentTo('POST', '/threads/thread01/seen').some(({ query }) => query.opened === undefined)).toBe(true);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('the thread menu opens the days in a sheet', async ({ yak, page }) => {
        await openThread(yak);

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-snooze').click();
        await page.getByTestId('snooze-sheet').getByTestId('snooze-tomorrow').click();

        await expect(page.getByTestId('snooze-sheet')).toHaveCount(0);
        await expect(page.getByTestId('thread-snoozed')).toContainText('Snoozed until');
    });
});
