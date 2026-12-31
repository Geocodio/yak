import type { Page } from 'playwright/test';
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

test.describe('a link to a message while the history takes longer to load than the search for the message lasts', () => {
    for (const { name, saved, id } of [
        { name: 'marks and focuses a message that is in the page but hidden', saved: 'thread/conversation/long', id: 'message-4364294c-0876-3b54-a38f-e086e88612f1' },
        { name: 'marks and focuses a message that comes with the history', saved: 'thread/working', id: 'message-m1:1' },
    ]) {
        test(name, async ({ yak, page }) => {
            let release = () => {};
            const held = new Promise<void>((resolve) => (release = resolve));
            await page.route(/\/threads\/thread01\/events/, async (route) => {
                await held;
                await route.fallback();
            });
            await yak.open(saved, undefined, `/threads/thread01#${id}`);
            const message = page.locator(`[id="${id}"]`);
            await expect(page.locator(scrollerSelector)).toHaveAttribute('aria-busy', 'true');
            await expect(message).toBeHidden();
            await page.clock.runFor(4000);
            await expect(message).toBeHidden();

            release();

            await expect(message).toHaveAttribute('data-fragment-target', '');
            await expect(message).toBeFocused();
        });
    }
});

test.describe('an area that takes the focus only to scroll or to be read shows no outline', () => {
    for (const { name, saved, area } of [
        { name: 'the conversation', saved: 'thread/conversation/long', area: scrollerSelector },
        { name: 'the costs page', saved: 'costs/index', area: '[role="region"][aria-label="Costs"]' },
        { name: 'the usage page', saved: 'usage-limits/index', area: '[role="region"][aria-label="Usage"]' },
        { name: 'the rendered prompt', saved: 'prompts/index', area: '[role="region"][aria-label="Rendered prompt"]' },
    ]) {
        test(name, async ({ yak, page }) => {
            await yak.open(saved);
            const element = page.locator(area);
            await expect(element).not.toHaveAttribute('aria-busy', 'true');

            await page.keyboard.press('Shift');
            await element.focus();

            await expect(page.locator(`${area}:focus-visible`)).toHaveCount(1);
            await expect(element).toHaveCSS('outline-style', 'none');
        });
    }

    test('the message a link points at, once its mark is gone', async ({ yak, page }) => {
        await yak.open('thread/conversation/long', undefined, '/threads/thread01#turn-task0002');
        const message = page.locator(`[id="${yak.props.turnAnchors.task0002 as string}"]`);

        await expect(message).toHaveAttribute('data-fragment-target', '');
        await expect(message).toHaveCSS('outline-style', 'solid');
        await page.clock.fastForward(2000);
        await expect(message).not.toHaveAttribute('data-fragment-target');

        await expect(message).toBeFocused();
        await expect(message).toHaveCSS('outline-style', 'none');
    });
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

test('offers the newest entry when a note arrives above the live line while the reader is scrolled up', async ({ yak, page }) => {
    await yak.open('thread/phone/running');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    // The open steps make the conversation taller than the window.
    await page.getByTestId('thread-steps-toggle').click();
    await expect.poll(() => page.getByTestId('step-row').count()).toBeGreaterThan(100);
    await page.locator(scrollerSelector).hover();
    await page.mouse.wheel(0, -2000);
    await expect.poll(() => gapToBottom(page)).toBeGreaterThan(400);

    yak.append('entry', { role: 'assistant', messageId: 'note1', blocks: [{ type: 'text', text: 'Next I run the tests.', html: '<p>Next I run the tests.</p>' }] });

    await expect(page.getByTestId('thread-jump-to-newest')).toBeVisible();
});

/** The tab goes to the background and comes back, with `whileHidden` run in between. */
async function leaveAndReturn(page: Page, whileHidden: () => Promise<void> = async () => {}): Promise<void> {
    const setVisibility = (state: string) => page.evaluate((visibility) => {
        Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility });
        document.dispatchEvent(new Event('visibilitychange'));
    }, state);
    await setVisibility('hidden');
    await whileHidden();
    await setVisibility('visible');
}

test('comes back to the newest entry after the reader left the page at the bottom', async ({ yak, page }) => {
    serveTallPictures(yak);
    await yak.open('thread/conversation/long');
    await expect.poll(() => picturesLoaded(page)).toBe(true);
    await expect.poll(() => gapToBottom(page)).toBeLessThan(2);

    // The browser keeps or moves the page meanwhile, as a resumed phone tab or a page from the back cache can.
    await leaveAndReturn(page, () => page.evaluate((selector) => void ((document.querySelector(selector) as HTMLElement).scrollTop = 0), scrollerSelector));

    await expect.poll(() => gapToBottom(page)).toBeLessThan(2);
    await expect(page.getByTestId('thread-jump-to-newest')).toHaveCount(0);
});

test('keeps the place of a reader who scrolled up before leaving the page', async ({ yak, page }) => {
    serveTallPictures(yak);
    await yak.open('thread/conversation/long');
    await expect.poll(() => picturesLoaded(page)).toBe(true);
    await expect.poll(() => gapToBottom(page)).toBeLessThan(2);
    await page.locator(scrollerSelector).hover();
    await page.mouse.wheel(0, -1000);
    await expect.poll(() => gapToBottom(page)).toBeGreaterThan(400);
    const before = await gapToBottom(page);

    await leaveAndReturn(page);
    await page.clock.fastForward(1000);

    expect(await gapToBottom(page)).toBe(before);
});

test('follows a reply that arrives just after the reader opened a fold that still fits', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1280, height: 2400 });
    await yak.open('thread/conversation/folded');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    const isScrollable = () => page.locator(scrollerSelector).evaluate((box) => box.scrollHeight > box.clientHeight);
    const toggle = page.getByTestId('thread-steps-toggle').first();
    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect.poll(() => page.locator('.fold').evaluateAll((folds) => folds.length > 0 && folds.every((fold) => fold.getAnimations().length === 0))).toBe(true);
    expect(await isScrollable()).toBe(false);

    // The fold has had its time, and the click still holds the conversation in place.
    await page.clock.fastForward(400);
    const text = 'The import reads the file in chunks.';
    yak.append('entry', { role: 'assistant', messageId: 'reply1', blocks: [{ type: 'text', text, html: `<p>${text}</p>`.repeat(100) }] });
    await expect.poll(isScrollable).toBe(true);
    await page.clock.fastForward(1000);

    await expect.poll(() => gapToBottom(page)).toBeLessThan(2);
    await expect(page.getByTestId('thread-jump-to-newest')).toHaveCount(0);
});

test('keeps a fold that the reader opened at the bottom in place when it grows past the bottom', async ({ yak, page }) => {
    await yak.open('thread/conversation/folded');
    await expect.poll(() => gapToBottom(page)).toBeLessThan(2);
    const toggle = page.getByTestId('thread-steps-toggle').last();
    await toggle.scrollIntoViewIfNeeded();
    await expect.poll(() => gapToBottom(page)).toBeLessThan(2);
    const before = (await toggle.boundingBox())!.y;
    await page.addStyleTag({ content: ':root { --motion-fold: 1000s !important; }' });

    // The fold starts with a few pixels, which leave the reader near the bottom, and then opens in full.
    const [first, full] = await toggle.evaluate(async (button) => {
        const nextFrame = () => new Promise((resolve) => requestAnimationFrame(() => setTimeout(resolve)));
        (button as HTMLElement).click();
        let motions: Animation[] = [];
        while (motions.length === 0) {
            await nextFrame();
            motions = document.getAnimations().filter((motion) => motion instanceof CSSTransition && motion.transitionProperty === 'height');
        }
        const panel = (motions[0].effect as KeyframeEffect).target as HTMLElement;
        while (panel.offsetHeight < 2) {
            motions[0].currentTime = Number(motions[0].currentTime) + 900;
            await nextFrame();
        }
        const low = panel.offsetHeight;
        // A slow device can take longer over a frame than the whole fold should take.
        await new Promise((resolve) => setTimeout(resolve, 320));
        motions[0].finish();
        await nextFrame();

        return [low, panel.offsetHeight];
    });
    expect(first).toBeLessThan(4);
    expect(full).toBeGreaterThan(100);
    // The click no longer holds the conversation, so a follow that is still owed would run now.
    await page.clock.fastForward(1500);

    expect((await toggle.boundingBox())!.y).toBeCloseTo(before, 0);
    expect(await gapToBottom(page)).toBeGreaterThan(20);
});
