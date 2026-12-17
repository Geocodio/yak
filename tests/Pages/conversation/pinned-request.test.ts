import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';
import type { ThreadMessage } from '@/types/threads';
import { gapToBottom, scrollerSelector } from './helpers.ts';

/** Scrolls the conversation so the message's top sits `offset` pixels below the scroller's top edge; `'past'` puts all of it just above that edge. */
const scrollMessageTo = (page: Page, id: string, offset: number | 'past') => page.evaluate(({ selector, id, offset }) => {
    const box = document.querySelector(selector) as HTMLElement;
    const message = document.getElementById(id) as HTMLElement;
    const rect = message.getBoundingClientRect();
    box.scrollTop += rect.top - box.getBoundingClientRect().top - (offset === 'past' ? -(rect.height + 4) : offset);
}, { selector: scrollerSelector, id, offset });

/** The saved long thread has its requests one after another; space under each stands in for Yak's replies. */
async function openWithReplies(yak: { open: (name: string) => Promise<unknown> }, page: Page): Promise<void> {
    await yak.open('thread/conversation/long');
    await page.addStyleTag({ content: '[id^="message-"] { margin-bottom: 400px; }' });
    // A reader's scroll stops the conversation from following its newest entry, so the positions below stay put.
    await page.locator(scrollerSelector).hover();
    await page.mouse.wheel(0, -300);
    await expect.poll(() => gapToBottom(page)).toBeGreaterThan(200);
}

const elementId = (message: { uuid: string | null; id: string }) => `message-${message.uuid ?? message.id}`;

test('pins the request a reader scrolled past and swaps in the one before further up', async ({ yak, page }) => {
    await openWithReplies(yak, page);
    const messages = yak.props.messages.filter((message: ThreadMessage) => !message.isRetry);
    const pinned = page.getByTestId('thread-pinned-request');
    const [first, second] = [elementId(messages[1]), elementId(messages[2])];

    // The second request just left the top: what is on screen follows it.
    await scrollMessageTo(page, second, 'past');
    await expect(pinned).toHaveAttribute('data-shown', 'true');
    await expect(pinned).toHaveAttribute('data-message-id', second);
    await expect(pinned).toContainText('You');

    // Further up, past the start of the second request, the first one takes its place.
    await scrollMessageTo(page, first, 'past');
    await expect(pinned).toHaveAttribute('data-message-id', first);

    // A request that is still on screen is not pinned.
    await scrollMessageTo(page, first, 40);
    await expect(pinned).toHaveAttribute('data-shown', 'false');
});

test('jumps to the pinned request and lets the reader hide it until the next one', async ({ yak, page }) => {
    await openWithReplies(yak, page);
    const messages = yak.props.messages.filter((message: ThreadMessage) => !message.isRetry);
    const pinned = page.getByTestId('thread-pinned-request');
    const target = elementId(messages[3]);

    await scrollMessageTo(page, target, 'past');
    await expect(pinned).toHaveAttribute('data-message-id', target);
    await page.getByTestId('thread-pinned-request-jump').click();
    await expect.poll(() => page.evaluate(({ selector, target }) => Math.abs(document.getElementById(target)!.getBoundingClientRect().top - document.querySelector(selector)!.getBoundingClientRect().top) < 40, { selector: scrollerSelector, target })).toBe(true);
    await expect(pinned).toHaveAttribute('data-shown', 'false');

    await scrollMessageTo(page, target, 'past');
    await expect(pinned).toHaveAttribute('data-shown', 'true');
    await page.getByTestId('thread-pinned-request-hide').click();
    await expect(pinned).toHaveAttribute('data-shown', 'false');

    // The next request down brings the card back.
    const next = elementId(messages[4]);
    await scrollMessageTo(page, next, 'past');
    await expect(pinned).toHaveAttribute('data-message-id', next);
    await expect(pinned).toHaveAttribute('data-shown', 'true');
});

test('shows the whole request on a click', async ({ yak, page }) => {
    await openWithReplies(yak, page);
    const messages = yak.props.messages.filter((message: ThreadMessage) => !message.isRetry);
    const target = elementId(messages[3]);

    await scrollMessageTo(page, target, 'past');
    const toggle = page.getByTestId('thread-pinned-request-toggle');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
});
