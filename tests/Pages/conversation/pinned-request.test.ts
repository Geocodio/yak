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

/** Waits until the line has slid in. A click before that makes Playwright scroll the conversation to reach the line, which unpins the request. */
const lineInPlace = (page: Page) => expect(page.getByTestId('thread-pinned-request-jump')).toBeInViewport({ ratio: 1 });

test('pins the request a reader scrolled past and swaps in the one before further up', async ({ yak, page }) => {
    await openWithReplies(yak, page);
    const messages = yak.props.messages.filter((message: ThreadMessage) => !message.isRetry);
    const pinned = page.getByTestId('thread-pinned-request');
    const [first, second] = [elementId(messages[1]), elementId(messages[2])];

    // The second request just left the top: what is on screen follows it.
    await scrollMessageTo(page, second, 'past');
    await expect(pinned).toHaveAttribute('data-shown', 'true');
    await expect(pinned).toHaveAttribute('data-message-id', second);
    await expect(pinned).toContainText('You asked');

    // Further up, past the start of the second request, the first one takes its place.
    await scrollMessageTo(page, first, 'past');
    await expect(pinned).toHaveAttribute('data-message-id', first);

    // A request that is still on screen is not pinned.
    await scrollMessageTo(page, first, 40);
    await expect(pinned).toHaveAttribute('data-shown', 'false');
});

test('is one solid line over the whole width, so no cut text shows around it', async ({ yak, page }) => {
    await openWithReplies(yak, page, (messages) => {
        messages[3].bodyHtml = `<p>${'Please look at the export of the invoices. '.repeat(30)}</p><p>And at the dates.</p>`;
    });
    const messages = yak.props.messages.filter((message: ThreadMessage) => !message.isRetry);

    await scrollMessageTo(page, elementId(messages[3]), 'past');
    await expect(page.getByTestId('thread-pinned-request')).toHaveAttribute('data-message-id', elementId(messages[3]));

    const line = page.getByTestId('thread-pinned-request-jump');
    await expect.poll(async () => (await line.boundingBox())!.y - (await page.locator(scrollerSelector).boundingBox())!.y).toBe(0);
    const { width, height, x } = (await line.boundingBox())!;
    const view = await page.locator(scrollerSelector).evaluate((element) => ({ width: element.clientWidth, x: element.getBoundingClientRect().x }));

    expect({ width, x }).toEqual(view);
    expect(height).toBeLessThan(40);
    // A colour with an alpha part would let the replies shine through.
    expect(await line.evaluate((element) => getComputedStyle(element).backgroundColor)).toMatch(/^rgb\(/);
});

test('a click on the line jumps to the request', async ({ yak, page }) => {
    await openWithReplies(yak, page);
    const messages = yak.props.messages.filter((message: ThreadMessage) => !message.isRetry);
    const pinned = page.getByTestId('thread-pinned-request');
    const target = elementId(messages[3]);

    await scrollMessageTo(page, target, 'past');
    await expect(pinned).toHaveAttribute('data-message-id', target);
    await lineInPlace(page);
    await page.getByTestId('thread-pinned-request-jump').click();
    await expect.poll(() => page.evaluate(({ selector, target }) => Math.abs(document.getElementById(target)!.getBoundingClientRect().top - document.querySelector(selector)!.getBoundingClientRect().top) < 40, { selector: scrollerSelector, target })).toBe(true);
    // The mark is a ring 4 pixels around the request: its upper side shows below the edge too.
    await expect.poll(() => page.evaluate(({ selector, target }) => document.getElementById(target)!.getBoundingClientRect().top - document.querySelector(selector)!.getBoundingClientRect().top, { selector: scrollerSelector, target })).toBeGreaterThanOrEqual(4);
    await expect(pinned).toHaveAttribute('data-shown', 'false');
    // Its words exist once again: in the message itself.
    await expect(pinned).toHaveText('');
});

test('keeps what a person asked while Yak does a turn of its own', async ({ yak, page }) => {
    await openWithReplies(yak, page, (messages) => {
        Object.assign(messages[4], { authorName: 'Yak', author: { ...messages[4].author!, id: null, name: 'Yak' }, intent: 'record_walkthrough', text: 'Record a walkthrough', bodyHtml: '<p>Record a walkthrough</p>' });
    });
    const messages = yak.props.messages.filter((message: ThreadMessage) => !message.isRetry);

    await scrollMessageTo(page, elementId(messages[4]), 'past');

    await expect(page.getByTestId('thread-pinned-request')).toHaveAttribute('data-message-id', elementId(messages[3]));
});

test('a jump from the bottom reaches the request while the conversation grows', async ({ yak, page }) => {
    await yak.open('thread/conversation/long');
    await page.addStyleTag({ content: '[id^="message-"] { margin-bottom: 1400px; }' });
    await expect.poll(() => gapToBottom(page)).toBeLessThan(4);
    const pinned = page.getByTestId('thread-pinned-request');
    await expect(pinned).toHaveAttribute('data-shown', 'true');
    const target = (await pinned.getAttribute('data-message-id'))!;

    await lineInPlace(page);
    await page.getByTestId('thread-pinned-request-jump').click();
    // A streamed reply grows the conversation while the view is on its way up.
    await page.evaluate((target) => {
        const grown = document.createElement('div');
        grown.style.height = '300px';
        document.getElementById(target)!.closest('[class*="@container"]')!.appendChild(grown);
    }, target);

    await expect.poll(() => page.evaluate(({ selector, target }) => Math.abs(document.getElementById(target)!.getBoundingClientRect().top - document.querySelector(selector)!.getBoundingClientRect().top) < 40, { selector: scrollerSelector, target })).toBe(true);
});

test('review feedback, a note set or an email ends the line of the request before', async ({ yak, page }) => {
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

test('says who asked when it was somebody else', async ({ yak, page }) => {
    await openWithReplies(yak, page, (messages) => {
        Object.assign(messages[3], { authorName: 'Sam Lee', author: { ...messages[3].author!, id: 42, name: 'Sam Lee', firstName: 'Sam' } });
    });
    const messages = yak.props.messages.filter((message: ThreadMessage) => !message.isRetry);

    await scrollMessageTo(page, elementId(messages[3]), 'past');

    await expect(page.getByTestId('thread-pinned-request')).toContainText('Sam asked');
});

test('a Linear ticket name in the line is text, so a click on it only jumps to the request', async ({ yak, page }) => {
    let target = '';
    await openWithReplies(yak, page, (messages, props) => {
        target = elementId(messages[2]);
        messages[2].bodyHtml = '<p>Start from ENG-1612.</p>';
        props.linearMentions = { issueUrl: 'https://linear.app/acme/issue/', teamKeys: ['ENG'] };
    });
    await scrollMessageTo(page, target, 'past');
    const pinned = page.getByTestId('thread-pinned-request');
    await expect(pinned).toHaveAttribute('data-message-id', target);

    // The message itself has the link; its copy in the line, which is a button, does not.
    await expect(page.locator(`[id="${target}"] a[data-linear-issue]`)).toHaveCount(1);
    await expect(pinned).toContainText('Start from ENG-1612.');
    await expect(pinned.locator('a')).toHaveCount(0);
    await lineInPlace(page);
    await pinned.getByText('Start from ENG-1612.').click();
    await expect(page.locator(`[id="${target}"]`)).toBeInViewport({ ratio: 1 });
});
