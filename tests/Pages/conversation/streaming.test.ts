import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';
import { gapToBottom, scrollerSelector } from './helpers.ts';

const reply = '## Scrubbed heading\n\nScrubbed **bold** words and a [link](https://example.test).\n\n- first item\n- second item\n\n```php\necho 1;\n```\n\n| Name | Count |\n| --- | --- |\n| a | 1 |\n\nScrubbed closing paragraph.';
const html = '<h2>Scrubbed heading</h2><p>Scrubbed <strong>bold</strong> words and a <a href="https://example.test">link</a>.</p><ul><li>first item</li><li>second item</li></ul><pre><code>echo 1;\n</code></pre><table><thead><tr><th>Name</th><th>Count</th></tr></thead><tbody><tr><td>a</td><td>1</td></tr></tbody></table><p>Scrubbed closing paragraph.</p>';
const message = (page: Page) => page.getByTestId('thread-claude-message').last();

/** A reader's wheel turn up, as a person does it. */
async function scrollUp(page: Page): Promise<void> {
    await page.locator(scrollerSelector).hover();
    await page.mouse.wheel(0, -400);
}

async function openStreaming(yak: Yak): Promise<void> {
    await yak.open('thread/conversation/streaming');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
}

/** Streams the text in the chunks a model sends, the way the server publishes them. */
function stream(yak: Yak, text: string, chunks = 4): void {
    const size = Math.ceil(text.length / chunks);

    for (let offset = 0; offset < text.length; offset += size) {
        yak.append('delta', { blockKey: 's1:0', kind: 'text', text: text.slice(offset, offset + size), offset });
    }
}

const finish = (yak: Yak, extra: Record<string, unknown> = {}): void => yak.append('entry', { role: 'assistant', messageId: 's1', blocks: [{ type: 'text', text: reply, html, ...extra }] });

/** Where the message sits in the conversation, whatever the scroll position is. */
const layoutTop = (page: Page) => message(page).evaluate((element) => {
    let offset = 0;

    for (let node = element as HTMLElement | null; node !== null; node = node.offsetParent as HTMLElement | null) {
        offset += node.offsetTop;
    }

    return offset;
});

const box = async (page: Page) => (await message(page).boundingBox()) as { x: number; y: number; width: number; height: number };

test('does not move the reply when it finishes', async ({ yak, page }) => {
    await openStreaming(yak);
    stream(yak, reply);
    await expect(message(page)).toContainText('Scrubbed closing paragraph.');
    await expect(message(page)).toHaveAttribute('aria-busy', 'true');
    // The reply stays in view while the box is measured.
    const before = { top: await layoutTop(page), height: (await box(page)).height };
    const textBefore = await message(page).innerText();

    finish(yak);
    await expect(message(page)).not.toHaveAttribute('aria-busy', 'true');

    expect(await layoutTop(page)).toBe(before.top);
    expect((await box(page)).height).toBeCloseTo(before.height, 0);
    expect((await message(page).innerText()).startsWith(textBefore.trimEnd().split('\n').slice(0, 2).join('\n'))).toBe(true);
    await expect(message(page).getByRole('heading', { name: 'Scrubbed heading' })).toBeVisible();
});

test('shows streamed text formatted while it arrives', async ({ yak, page }) => {
    await openStreaming(yak);
    stream(yak, reply, 1);

    const streaming = message(page);
    await expect(streaming).toHaveAttribute('aria-busy', 'true');
    await expect(streaming.getByRole('heading', { name: 'Scrubbed heading' })).toBeVisible();
    await expect(streaming.getByRole('listitem')).toHaveCount(2);
    await expect(streaming.locator('pre')).toBeVisible();
    await expect(streaming.getByRole('table')).toBeVisible();
    const text = await streaming.innerText();
    expect(text).not.toContain('**');
    expect(text).not.toMatch(/^\s*\|/m);
    expect(text).not.toMatch(/^\s*#/m);
});

test('a stopped reply keeps its text and shows the marker without moving', async ({ yak, page }) => {
    await openStreaming(yak);
    stream(yak, reply);
    await expect(message(page)).toContainText('Scrubbed closing paragraph.');
    const before = await layoutTop(page);

    yak.append('entry', { role: 'assistant', messageId: 's1', blocks: [{ type: 'text', text: reply, html }], cutOff: true, cutReason: 'stopped' });

    await expect(page.getByTestId('thread-cut-marker')).toContainText('Reply stopped');
    await expect(message(page)).toContainText('Scrubbed heading');
    expect(await layoutTop(page)).toBe(before);
});

test.describe('the scroll position while a reply streams', () => {
    test('stays where a reader who scrolled up left it', async ({ yak, page }) => {
        await openStreaming(yak);
        stream(yak, reply.slice(0, 80), 2);
        await expect(message(page)).toContainText('Scrubbed heading');
        await scrollUp(page);
        await expect.poll(() => gapToBottom(page)).toBeGreaterThan(100);
        const before = await page.evaluate((selector) => (document.querySelector(selector) as HTMLElement).scrollTop, scrollerSelector);
        expect(before).toBeGreaterThan(0);

        stream(yak, reply.repeat(2));
        finish(yak);
        await expect(message(page)).not.toHaveAttribute('aria-busy', 'true');

        expect(await page.evaluate((selector) => (document.querySelector(selector) as HTMLElement).scrollTop, scrollerSelector)).toBeCloseTo(before, 0);
    });

    test('follows a large growth to the bottom', async ({ yak, page }) => {
        await openStreaming(yak);
        stream(yak, reply, 3);
        await expect(message(page)).toContainText('Scrubbed heading');

        await message(page).evaluate((element) => { element.style.paddingBottom = '300px'; });
        await expect.poll(() => gapToBottom(page)).toBeLessThanOrEqual(1);

        finish(yak);
        await expect(message(page)).not.toHaveAttribute('aria-busy', 'true');
        await expect.poll(() => gapToBottom(page)).toBeLessThanOrEqual(1);
    });

    test('jumps to the newest message from the pill', async ({ yak, page }) => {
        await openStreaming(yak);
        stream(yak, reply.slice(0, 80), 2);
        await scrollUp(page);
        await expect.poll(() => gapToBottom(page)).toBeGreaterThan(100);
        stream(yak, reply.repeat(2));
        await expect(page.getByTestId('thread-jump-to-newest')).toBeVisible();
        // The pill sits above the messages it floats over, so a click lands on it.
        expect(
            await page.getByTestId('thread-jump-to-newest').evaluate((pill) => {
                const box = pill.getBoundingClientRect();

                return pill.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
            }),
        ).toBe(true);

        await page.getByTestId('thread-jump-to-newest').click();

        await expect.poll(() => gapToBottom(page)).toBeLessThanOrEqual(1);
    });
});

test('opens a thread caught mid-reply at the newest message, without easing down from the top', async ({ yak, page }) => {
    let release = (): void => {};
    const held = new Promise<void>((resolve) => (release = resolve));
    // The history the page catches up on ends in a reply that is still streaming.
    yak.answer('GET', '/threads/thread01/events', async () => {
        await held;
        const feed = yak.answers['/threads/thread01/events'];
        const delta = { sequence: feed.latestSequence + 1, type: 'delta', createdAt: feed.events.at(-1).createdAt, data: { blockKey: 's1:0', kind: 'text', text: reply, offset: 0 } };

        return { json: { events: [...feed.events, delta], latestSequence: delta.sequence } };
    });
    await yak.open('thread/conversation/streaming');

    // The gap in the first frame painted after the conversation shows. An observer runs just before the paint, after the
    // page's own; an animation frame can also run without a paint.
    const gapWhenShown = page.evaluate((selector) => new Promise<number>((resolve) => {
        const box = document.querySelector(selector) as HTMLElement;
        const observer = new ResizeObserver(() => {
            if (box.getAttribute('aria-busy') === 'false') {
                observer.disconnect();
                resolve(box.scrollHeight - box.scrollTop - box.clientHeight);
            }
        });
        [...box.children].forEach((child) => observer.observe(child));
    }), scrollerSelector);
    release();

    expect(await gapWhenShown).toBeLessThan(2);
    await expect(message(page)).toHaveAttribute('aria-busy', 'true');
    // The reply slides up into place, and the view does not go up with it.
    await message(page).evaluate((row) => Promise.all(row.getAnimations().map((animation) => animation.finished)));
    expect(await gapToBottom(page)).toBeLessThan(2);
});
