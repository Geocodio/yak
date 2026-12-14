import type { Page } from 'playwright/test';
import type { Yak } from '../support/yak.ts';

type Json = any; // eslint-disable-line @typescript-eslint/no-explicit-any

/**
 * Stands in for the iPhone app: the page believes it runs in the web view, and every message it posts to the app lands in
 * `window.__yakEmbedLog`, the log that a page rendered for the test suite keeps. Call it before `yak.open`.
 */
export async function runInApp(page: Page): Promise<void> {
    await page.addInitScript(() => {
        (window as unknown as { webkit: unknown }).webkit = { messageHandlers: { yak: { postMessage: (message: unknown) => ((window as unknown as { __yakEmbedLog: unknown[] }).__yakEmbedLog ??= []).push(message) } } };
    });
}

/** The messages of this type that the page has posted to the app so far. */
export function sentToApp(page: Page, type: string): Promise<Json[]> {
    return page.evaluate((wanted) => ((window as unknown as { __yakEmbedLog?: Json[] }).__yakEmbedLog ?? []).filter((message) => message.type === wanted), type);
}

/** What the app sends to the page: `window.__yakEmbed.receive`. */
export function fromApp(page: Page, message: Json): Promise<void> {
    return page.evaluate((payload) => (window as unknown as { __yakEmbed: { receive: (message: unknown) => void } }).__yakEmbed.receive(payload), message);
}

/** Opens a saved embed thread. */
export function openEmbedThread(yak: Yak, name: string, change?: (props: Json) => void) {
    return yak.open(`thread/embed/${name}`, change);
}
