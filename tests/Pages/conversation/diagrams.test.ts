import type { Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';

const flowchart = 'flowchart LR\n    A[List the behaviors] --> B[Measure the old tests] --> C[Write new tests from the list] --> D[Plant bugs] --> E[Compare]';
const block = (source: string) => `<p>How it went.</p><pre><code class="language-mermaid">${source.replaceAll('>', '&gt;')}\n</code></pre>`;
const diagram = (page: Page) => page.getByTestId('diagram');

/** Opens a thread whose last reply is a summary card with this html. */
async function openSummary(yak: Yak, summaryHtml: string): Promise<void> {
    const events = savedPage('thread/conversation/solo').answers!['/threads/thread01/events'];
    const reply = events.events.findLast((event: { data: { blocks?: { type: string }[] } }) => event.data.blocks?.some((part) => part.type === 'text'));
    reply.data.blocks = [{ type: 'text', text: '## Summary', html: '<h2>Summary</h2>', workSummary: { summaryHtml, checks: [], restHtml: '' } }];
    yak.answer('GET', '/threads/thread01/events', { json: events });
    await yak.open('thread/conversation/solo');
}

const drawnWidth = (page: Page) => diagram(page).locator('img').evaluate((image: HTMLImageElement) => image.naturalWidth);

test('a block that is not a valid diagram keeps its text, and the next one is still drawn', async ({ yak, page }) => {
    await openSummary(yak, block('flowchart LR\n    A[Not closed --> B') + block(flowchart));

    await expect(diagram(page)).toHaveCount(1);
    await expect.poll(() => drawnWidth(page)).toBeGreaterThan(300);
    await expect(page.getByTestId('work-summary').locator('pre').first()).toBeVisible();
    await expect(page.getByTestId('work-summary').locator('pre').last()).toBeHidden();
});

test('a diagram takes the colors of the side that shows', async ({ yak, page }) => {
    await page.emulateMedia({ colorScheme: 'light' });
    await openSummary(yak, block(flowchart));
    const image = diagram(page).getByRole('img');
    await expect(image).toBeVisible();
    const light = (await image.getAttribute('src'))!;

    await page.emulateMedia({ colorScheme: 'dark' });

    await expect(image).not.toHaveAttribute('src', light);
    await expect(diagram(page)).toHaveCount(1);
});

test('a reply that is still arriving shows the text, and the diagram when it is complete', async ({ yak, page }) => {
    const reply = `How it went.\n\n\`\`\`mermaid\n${flowchart}\n\`\`\``;
    const message = page.getByTestId('thread-claude-message').last();
    await yak.open('thread/conversation/streaming');
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

    yak.append('delta', { blockKey: 's1:0', kind: 'text', text: reply, offset: 0 });
    await expect(message.locator('pre')).toContainText('flowchart LR');
    await expect(diagram(page)).toHaveCount(0);

    yak.append('entry', { role: 'assistant', messageId: 's1', blocks: [{ type: 'text', text: reply, html: block(flowchart) }] });
    await expect(message.getByTestId('diagram')).toBeVisible();
    await expect(message.locator('pre')).toBeHidden();
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('a wide diagram fits its card, and a tap opens it at a readable size', async ({ yak, page }) => {
        await openSummary(yak, block(flowchart));
        const image = diagram(page).getByRole('img');
        await expect(image).toBeVisible();
        const box = (await image.boundingBox())!;
        expect(box.x + box.width).toBeLessThan(390);

        await diagram(page).click();
        const opened = page.getByTestId('media-lightbox-diagram');
        await expect(opened).toBeVisible();
        expect((await opened.getByRole('img').boundingBox())!.width).toBeCloseTo(await drawnWidth(page), 0);
        expect(await opened.evaluate((panel) => panel.scrollWidth > panel.clientWidth)).toBe(true);

        await page.keyboard.press('Escape');
        await expect(opened).toHaveCount(0);
        await expect(diagram(page)).toBeFocused();
    });
});
