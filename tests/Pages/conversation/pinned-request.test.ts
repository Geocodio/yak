import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';
import type { ThreadMessage, ThreadPageData } from '@/types/threads';
import { gapToBottom, scrollerSelector } from './helpers.ts';

/** Scrolls the conversation so the message's top sits `offset` pixels below the scroller's top edge; `'past'` puts all of it just above that edge. */
const scrollMessageTo = (page: Page, id: string, offset: number | 'past') => page.evaluate(({ selector, id, offset }) => {
    const box = document.querySelector(selector) as HTMLElement;
    const message = document.getElementById(id) as HTMLElement;
    const rect = message.getBoundingClientRect();
    box.scrollTop += rect.top - box.getBoundingClientRect().top - (offset === 'past' ? -(rect.height + 4) : offset);
}, { selector: scrollerSelector, id, offset });

/** The saved long thread has its requests one after another; space under each stands in for Yak's replies. */
async function openWithReplies(yak: Yak, page: Page, change?: (messages: ThreadMessage[], props: ThreadPageData) => void): Promise<void> {
    await yak.open('thread/conversation/long', (props) => change?.(props.messages.filter((message) => !message.isRetry), props));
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

test('a jump from the bottom reaches the request while the conversation grows', async ({ yak, page }) => {
    await yak.open('thread/conversation/long');
    await page.addStyleTag({ content: '[id^="message-"] { margin-bottom: 1400px; }' });
    await expect.poll(() => gapToBottom(page)).toBeLessThan(4);
    const pinned = page.getByTestId('thread-pinned-request');
    await expect(pinned).toHaveAttribute('data-shown', 'true');
    const target = (await pinned.getAttribute('data-message-id'))!;

    await page.getByTestId('thread-pinned-request-jump').click();
    // A streamed reply grows the conversation while the view is on its way up.
    await page.evaluate((target) => {
        const grown = document.createElement('div');
        grown.style.height = '300px';
        document.getElementById(target)!.closest('[class*="@container"]')!.appendChild(grown);
    }, target);

    await expect.poll(() => page.evaluate(({ selector, target }) => Math.abs(document.getElementById(target)!.getBoundingClientRect().top - document.querySelector(selector)!.getBoundingClientRect().top) < 40, { selector: scrollerSelector, target })).toBe(true);
});

test('review feedback, a note set or an email ends the card of the request before', async ({ yak, page }) => {
    await openWithReplies(yak, page, (messages) => {
        messages[3].email = { noteHtml: '<p>Please look at this</p>', forwarded: null };
    });
    const messages = yak.props.messages.filter((message: ThreadMessage) => !message.isRetry);
    const pinned = page.getByTestId('thread-pinned-request');

    await scrollMessageTo(page, elementId(messages[4]), 'past');
    await expect(pinned).toHaveAttribute('data-message-id', elementId(messages[4]));

    // Over the replies to the email, the request before it is not the one they answer.
    await scrollMessageTo(page, elementId(messages[3]), 'past');
    await expect(pinned).not.toHaveAttribute('data-message-id', elementId(messages[4]));
    await expect(pinned).toHaveAttribute('data-shown', 'false');

    await scrollMessageTo(page, elementId(messages[2]), 'past');
    await expect(pinned).toHaveAttribute('data-message-id', elementId(messages[2]));
    await expect(pinned).toHaveAttribute('data-shown', 'true');
});

test('shows the picture a channel request shows on its message', async ({ yak, page }) => {
    const picture = 'data:image/svg+xml,%3Csvg xmlns="http://www.w3.org/2000/svg" width="20" height="20"/%3E';
    await openWithReplies(yak, page, (messages) => {
        messages[3].channelCard = { channel: 'slack', url: null, reference: '#dev', title: null, avatarUrl: picture, mentions: [] };
    });
    const messages = yak.props.messages.filter((message: ThreadMessage) => !message.isRetry);

    await scrollMessageTo(page, elementId(messages[3]), 'past');
    await expect(page.getByTestId('thread-pinned-request')).toHaveAttribute('data-message-id', elementId(messages[3]));
    await expect(page.getByTestId('thread-pinned-request').locator('img')).toHaveAttribute('src', picture);
});

test('a Linear ticket name in the pinned request is text, so a click on it only opens the card', async ({ yak, page }) => {
    let target = '';
    await openWithReplies(yak, page, (messages, props) => {
        target = elementId(messages[2]);
        messages[2].bodyHtml = '<p>Start from ENG-1612.</p>';
        props.linearMentions = { issueUrl: 'https://linear.app/acme/issue/', teamKeys: ['ENG'] };
    });
    await scrollMessageTo(page, target, 'past');
    const pinned = page.getByTestId('thread-pinned-request');
    await expect(pinned).toHaveAttribute('data-message-id', target);

    // The message itself has the link; its copy in the pinned card, which is a button, does not.
    await expect(page.locator(`[id="${target}"] a[data-linear-issue]`)).toHaveCount(1);
    await expect(pinned).toContainText('Start from ENG-1612.');
    await expect(pinned.locator('a[data-linear-issue]')).toHaveCount(0);
    await pinned.getByText('Start from ENG-1612.').click();
    await expect(page.getByTestId('thread-pinned-request-toggle')).toHaveAttribute('aria-expanded', 'true');
});
