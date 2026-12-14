import { expect, test } from '../support/yak.ts';

const row = (thread: string) => `[data-testid="board-row-${thread}"]`;

test('names the co-owner a sub-thread waits for, and the person who took another one over', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await yak.open('thread/families/co-owner-owner');

    await expect(page.locator(row('web00001')).getByTestId('board-row-line')).toContainText('Waits for a co-owner: Priya');
    await expect(page.getByTestId('board-title')).toContainText('0 of 2 ready');
    await page.locator(row('dcs00001')).getByTestId('board-row-more').click();
    yak.answer('POST', '/threads/dcs00001/stack/take-over', () => {
        const docs = yak.props.board.rows[1];
        docs.takenOver = 'You drive this now';
        docs.actions = { ...docs.actions, canOverride: false };
    });
    await page.getByTestId('board-take-over').click();
    expect((await yak.waitForSent('POST', '/threads/dcs00001/stack/take-over')).body ?? {}).toEqual({});

    await expect(page.locator(row('dcs00001')).getByTestId('board-row-line')).toContainText('You drive this now');
    await page.locator(row('dcs00001')).getByTestId('board-row-more').click();
    await expect(page.getByTestId('board-open-page')).toBeVisible();
    await expect(page.getByTestId('board-take-over')).toHaveCount(0);
    await expect(page.getByTestId('board-split')).toHaveCount(0);
    await expect(page.getByTestId('board-leave-out')).toHaveCount(0);
});

test.describe('at a narrow desktop width', () => {
    test.use({ viewport: { width: 1024, height: 768 } });

    test('keeps the title readable next to a long state, on the line below it', async ({ yak, page }) => {
        await yak.open('thread/families/co-owner-asked');
        await expect(page.locator(row('web00001'))).toBeVisible();

        // Next to the title there is no room for words this long, so they stand on the line below it.
        await expect(page.getByTestId('thread-status-pill-below')).toContainText('Customer notifications: Decide as co-owner');
        await expect(page.getByTestId('thread-status-pill')).toBeHidden();
        await expect(page.getByTestId('thread-title')).toContainText('Add team invites');
        const measured = await page.evaluate(() => {
            const box = (id: string) => document.querySelector(`[data-testid="${id}"]`)!.getBoundingClientRect();
            const [title, pill, tools] = [box('thread-title'), box('thread-status-pill-below'), box('thread-dock-toggles')];
            const shown = document.querySelector('[data-testid="thread-status-pill-below"]') as HTMLElement;

            return { titleIsReadable: title.width >= 64, isClearOfTitle: title.bottom <= pill.top, isClearOfTools: pill.right <= tools.left, isWhole: shown.scrollWidth <= shown.clientWidth };
        });
        expect(measured).toEqual({ titleIsReadable: true, isClearOfTitle: true, isClearOfTools: true, isWhole: true });
    });
});

test('says Failed on the page of the sub-thread that failed', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await yak.open('thread/families/co-owner-failed-sub-thread');

    await expect(page.getByTestId('thread-status-pill')).toContainText('Failed');
});
