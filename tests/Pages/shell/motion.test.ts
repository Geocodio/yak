import type { Page } from 'playwright/test';
import { expect, test, type Json } from '../support/yak.ts';

/** Every motion stands still at its start, so a test can look at it and then let it end. */
const slowMotion = (page: Page) => page.addStyleTag({ content: ':root { --motion-in: 1000s !important; --motion-out: 1000s !important; --motion-fold: 1000s !important; }' });
const moving = (page: Page, testId: string) => page.getByTestId(testId).evaluate((element) => {
    const panel = element.closest('.fold') ?? element;

    return panel.getAnimations().map((animation) => (animation as CSSTransition).transitionProperty).sort();
});
const finish = (page: Page) => page.evaluate(() => document.getAnimations().filter((animation) => animation instanceof CSSTransition).forEach((animation) => animation.finish()));

test('sub-threads that show from the start do not move, and fold and unfold smoothly after', async ({ yak, page }) => {
    await yak.open('threads/new');
    const children = page.getByTestId('thread-children-parent01');
    await expect(children).toBeVisible();
    expect(await moving(page, 'thread-children-parent01')).toEqual([]);
    await slowMotion(page);

    await page.getByTestId('thread-toggle-parent01').click();
    await expect.poll(() => moving(page, 'thread-children-parent01')).toEqual(['height', 'opacity']);
    // The rows are still in the page while they fold away, and take no click or focus.
    const panel = page.locator('.fold', { has: children });
    await expect(panel).toHaveJSProperty('inert', true);
    await finish(page);
    await expect(children).toHaveCount(0);

    await page.getByTestId('thread-toggle-parent01').click();
    await expect.poll(() => moving(page, 'thread-children-parent01')).toEqual(['height', 'opacity', 'overflow-x', 'overflow-y']);
    await expect(panel).toHaveJSProperty('inert', false);
    const target = await panel.evaluate((element) => parseFloat(getComputedStyle(element).getPropertyValue('--collapsible-panel-height')));
    await finish(page);
    // The height it moves to is the height it keeps: nothing jumps at the end.
    await expect.poll(async () => (await panel.boundingBox())?.height).toBeCloseTo(target, 0);
    await expect(children).toBeVisible();
    await expect(panel).toHaveCSS('overflow', 'visible');
});

test('folding a group slides the rows below it, without the tint of a row that is new', async ({ yak, page }) => {
    await yak.open('threads/new', (props: Json) => {
        props.threadList.collapsedGroups = [];
    });
    const toggle = page.locator('[data-testid^="thread-group-toggle-"]').first();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    const motions = () => page.evaluate(() => document.getAnimations().map(({ id }) => id).filter((id) => id.startsWith('list-')));
    // Read in the same step as the click, before a motion can end.
    const click = () => toggle.evaluate(async (button) => {
        (button as HTMLElement).click();
        await Promise.resolve();
    }).then(motions);

    expect(await click()).toContain('list-slide');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    const opening = await click();
    expect(opening).toContain('list-unfold');
    expect(opening).not.toContain('list-tint');
});

for (const reducedMotion of ['no-preference', 'reduce'] as const) {
    test(`the pull request popover ${reducedMotion === 'reduce' ? 'takes its new height at once with reduced motion' : 'grows'} when its details arrive`, async ({ yak, page }) => {
        await page.emulateMedia({ reducedMotion });
        let arrive = () => {};
        const held = new Promise<void>((resolve) => (arrive = resolve));
        yak.answer('GET', /^\/threads\/[^/]+\/pull-requests$/, async () => {
            await held;
        });
        await yak.open('thread/pull-request-menu/one-clean');
        await page.getByTestId('view-pull-request-menu').click();
        const popup = page.getByTestId('pull-request-popup');
        await expect(page.getByTestId('pull-request-menu-loading')).toBeVisible();
        await expect(popup).toHaveCSS('opacity', '1');
        const low = (await popup.boundingBox())!.height;
        const seen = popup.evaluate((element) => new Promise<{ heights: number[]; isEased: boolean }>((resolve) => {
            const heights: number[] = [];
            let isEased = false;
            const look = () => {
                heights.push(element.getBoundingClientRect().height);
                const motions = element.getAnimations({ subtree: true });
                isEased ||= motions.some((motion) => (motion.effect as KeyframeEffect).getKeyframes().some((keyframe) => 'height' in keyframe));
                const isDone = element.querySelector('[data-testid="pull-request-status"]') !== null && motions.length === 0;
                if (isDone) {
                    resolve({ heights, isEased });
                } else {
                    requestAnimationFrame(look);
                }
            };
            look();
        }));
        arrive();

        const { heights, isEased } = await seen;
        expect(Math.max(...heights)).toBeGreaterThan(low + 100);
        expect(isEased).toBe(reducedMotion === 'no-preference');
    });
}

for (const reducedMotion of ['no-preference', 'reduce'] as const) {
    test(`the browser's own fold ${reducedMotion === 'reduce' ? 'opens and shuts at once with reduced motion' : 'opens smoothly'}`, async ({ yak, page }) => {
        await page.emulateMedia({ reducedMotion });
        await yak.open('pr-reviews/for-pr');
        const fold = page.getByTestId('pr-description');
        await expect(fold).toBeVisible();
        await slowMotion(page);

        // Chrome does not list the motion of this pseudo-element, so its height right after each click has to tell.
        const [shut, opened, shutAgain] = await fold.evaluate((details: HTMLElement) => {
            const heightAfterClick = () => {
                details.querySelector('summary')!.click();

                return details.offsetHeight;
            };

            return [details.offsetHeight, heightAfterClick(), heightAfterClick()];
        });

        await expect(fold).toHaveJSProperty('open', false);
        expect(opened > shut + 10).toBe(reducedMotion === 'reduce');
        expect(shutAgain).toBe(shut);
    });
}
