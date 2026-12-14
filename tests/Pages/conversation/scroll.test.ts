import { expect, test } from '../support/yak.ts';
import { gapToBottom, picturesLoaded, scrollerSelector, serveTallPictures } from './helpers.ts';

test('opens a long thread with tall late-loading pictures at the newest entry', async ({ yak, page }) => {
    serveTallPictures(yak);
    await yak.open('thread/conversation/long');

    await expect.poll(() => gapToBottom(page)).toBeLessThan(80);
    await expect(page.getByTestId('thread-jump-to-newest')).toHaveCount(0);
});

test('keeps following when content keeps growing between frames', async ({ yak, page }) => {
    serveTallPictures(yak);
    await yak.open('thread/conversation/long');
    await expect.poll(() => picturesLoaded(page)).toBe(true);
    await expect.poll(() => gapToBottom(page)).toBeLessThan(80);

    // Late media grows the page in a task after the follow already pinned the bottom, as an image load does.
    await page.evaluate((selector) => {
        const inner = (document.querySelector(selector) as HTMLElement).firstElementChild as HTMLElement;
        const append = () => {
            const block = document.createElement('div');
            block.style.height = '600px';
            inner.appendChild(block);
        };
        let rounds = 0;
        new ResizeObserver(() => {
            if (rounds++ < 4) {
                setTimeout(append, 0);
            }
        }).observe(inner);
        append();
    }, scrollerSelector);

    await expect.poll(() => gapToBottom(page)).toBeLessThan(80);
    await expect(page.getByTestId('thread-jump-to-newest')).toHaveCount(0);
});

test('lets a reader scroll up a little from the bottom without snapping back', async ({ yak, page }) => {
    serveTallPictures(yak);
    await yak.open('thread/conversation/long');
    await expect.poll(() => picturesLoaded(page)).toBe(true);
    await expect.poll(() => gapToBottom(page)).toBeLessThan(2);

    // A trackpad scroll of a few lines.
    await page.locator(scrollerSelector).hover();
    await page.mouse.wheel(0, -30);
    await expect.poll(() => gapToBottom(page)).toBeGreaterThanOrEqual(28);
    await page.clock.fastForward(1000);

    // The conversation does not pull the reader back to the bottom.
    expect(await gapToBottom(page)).toBeGreaterThanOrEqual(28);
});

test.describe('an old link to a task or its questions', () => {
    test('scrolls to the message the old turn fragment names', async ({ yak, page }) => {
        serveTallPictures(yak);
        await yak.open('thread/conversation/long', undefined, '/threads/thread01#turn-task0002');
        const anchor = yak.props.turnAnchors.task0002 as string;

        await expect.poll(() => page.evaluate((id) => {
            const box = document.getElementById(id)?.getBoundingClientRect();

            return box !== undefined && box.top >= 0 && box.top < window.innerHeight;
        }, anchor)).toBe(true);
    });
});
