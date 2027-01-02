import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

/* A long conversation stays smooth only while a live event draws what it changed, and while nothing that moves for ever makes the browser draw the page in every frame. */

/** Counts how often the page draws the row of the person's message: the row measures the length of its words. */
async function countDraws(page: Page, html: string): Promise<() => Promise<number>> {
    await page.addInitScript((words) => {
        const replace = String.prototype.replace;
        Object.assign(window, { draws: 0 });
        String.prototype.replace = function (this: string, ...found: unknown[]) {
            if (String(this) === words && found[1] === '') {
                (window as unknown as { draws: number }).draws++;
            }

            return Reflect.apply(replace, this, found);
        } as typeof replace;
    }, html);

    return () => page.evaluate(() => (window as unknown as { draws: number }).draws);
}

test('a live event and the clock of a running subagent leave the messages that did not change alone', async ({ yak, page }) => {
    const html = '<p>Counts how often this is drawn</p>';
    const draws = await countDraws(page, html);
    await yak.open('thread/conversation/agents', (props) => {
        // The answer to a held step is never pinned, so only its row reads these words.
        Object.assign(props.messages[0], { bodyHtml: html, intent: 'held_step' });
    });
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    await expect(page.getByTestId('agent-card').filter({ hasText: 'Build company mockups' }).getByTestId('agent-stop')).toBeVisible();
    // The page reads its data once more right after it opens.
    await page.clock.runFor(1_000);
    await yak.waitForSent('GET', '/threads/thread01', 2);
    await page.clock.runFor(1_000);
    const opened = await draws();
    const reads = yak.sentTo('GET', '/threads/thread01').length;
    expect(opened).toBeGreaterThan(0);

    yak.append('delta', { blockKey: 's1:0', kind: 'text', text: 'A new answer', offset: 0 });
    await expect(page.getByText('A new answer')).toBeVisible();
    await page.clock.runFor(3_000);

    // Only a new read of the page's data may draw it again.
    expect(await draws() - opened).toBeLessThanOrEqual(yak.sentTo('GET', '/threads/thread01').length - reads);
});

test('what moves while Yak works moves without drawing the page again', async ({ yak, page }) => {
    await yak.open('thread/working');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    yak.append('entry', { role: 'assistant', messageId: 'm9', blocks: [{ type: 'tool_use', id: 't9', name: 'Bash', input: { command: 'npm test' } }] });
    await expect(page.getByText('npm test').first()).toBeVisible();

    const costly = await page.evaluate(() => document.getAnimations().flatMap((animation) => {
        const effect = animation.effect as KeyframeEffect;
        const properties = effect.getKeyframes().flatMap((frame) => Object.keys(frame)).filter((key) => !['offset', 'computedOffset', 'easing', 'composite', 'transform', 'translate', 'scale', 'rotate', 'opacity'].includes(key));
        // The browser cannot move a shape inside an svg by itself.
        const isInSvg = effect.target instanceof SVGElement && effect.target.ownerSVGElement !== null;

        return effect.getTiming().iterations === Infinity && (properties.length > 0 || isInSvg) ? [`${(animation as CSSAnimation).animationName}: ${isInSvg ? 'inside an svg' : properties.join(', ')}`] : [];
    }));

    expect(costly).toEqual([]);
});

test('a slow reload in the background does not start the progress bar, which would style the whole page again', async ({ yak, page }) => {
    await yak.open('thread/conversation/agents');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    await page.clock.runFor(1_000);
    await yak.waitForSent('GET', '/threads/thread01', 2);

    yak.answer('GET', '/threads/thread01', () => new Promise<undefined>(() => {}));
    const reads = yak.sentTo('GET', '/threads/thread01').length;
    yak.append('turn', { turnId: 99, state: 'completed' });
    await expect(async () => {
        await page.clock.runFor(500);
        expect(yak.sentTo('GET', '/threads/thread01').length).toBeGreaterThan(reads);
    }).toPass();
    await page.clock.runFor(2_000);

    await expect(page.locator('#nprogress')).toHaveCount(0);
    await expect(page.locator('html')).not.toHaveClass(/nprogress-busy/);
});
