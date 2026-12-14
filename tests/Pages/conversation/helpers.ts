import type { Page } from 'playwright/test';
import type { Yak } from '../support/yak.ts';

export const scrollerSelector = '[data-testid="thread-conversation-scroller"]';

/** How far the conversation is from its end, in pixels. */
export const gapToBottom = (page: Page): Promise<number> => page.evaluate((selector) => {
    const box = document.querySelector(selector) as HTMLElement;

    return Math.round(box.scrollHeight - box.scrollTop - box.clientHeight);
}, scrollerSelector);

/** Answers the pictures of the saved long thread with tall ones, after a short delay as a slow connection has. */
export function serveTallPictures(yak: Yak): void {
    yak.answer('GET', '/task-attachments/*', async () => {
        await new Promise((resolve) => setTimeout(resolve, 300));

        return { body: '<svg xmlns="http://www.w3.org/2000/svg" width="600" height="1400"><rect width="600" height="1400" fill="#cde"/></svg>', contentType: 'image/svg+xml' };
    });
}

/** Waits until every picture of the page has loaded, so that no later growth moves the conversation. */
export const picturesLoaded = (page: Page) => page.evaluate(() => [...document.images].every((image) => image.complete));
