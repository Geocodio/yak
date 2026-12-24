import { readFileSync } from 'node:fs';
import type { Page } from 'playwright/test';

const png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

/**
 * Fires a paste or a drop of a 1x1 image at the composer, the way a screenshot paste or a Finder drag arrives. The
 * name's bytes follow the image, so differently named files differ in content.
 */
export async function addImage(page: Page, kind: 'paste' | 'drop', name = 'image.png', target = '[data-testid="thread-composer-input"]'): Promise<void> {
    await page.evaluate(
        ({ base64, kind, name, target }) => {
            const bytes = new Uint8Array([...Uint8Array.from(atob(base64), (character) => character.charCodeAt(0)), ...new TextEncoder().encode(name)]);
            const transfer = new DataTransfer();
            transfer.items.add(new File([bytes], name, { type: 'image/png' }));
            const element = document.querySelector(target) as HTMLElement;
            const fire = (type: string) => element.dispatchEvent(kind === 'paste' ? new ClipboardEvent(type, { clipboardData: transfer, bubbles: true, cancelable: true }) : new DragEvent(type, { dataTransfer: transfer, bubbles: true, cancelable: true }));

            if (kind === 'drop') {
                fire('dragenter');
                fire('dragover');
            }

            fire(kind);
        },
        { base64: png, kind, name, target },
    );
}

export const pngBase64 = png;

/** The events of one type in the feed of a saved page, to put into the feed of another page. */
export function savedEvents(name: string, type: string): { type: string; data: Record<string, unknown> }[] {
    const saved = JSON.parse(readFileSync(new URL(`../../Fixtures/pages/thread/${name}.json`, import.meta.url), 'utf8'));

    return saved.answers['/threads/thread01/events'].events.filter((event: { type: string }) => event.type === type);
}

/** The text of every message that the browser keeps. */
export const keptIn = (page: Page): Promise<string[]> => page.evaluate(() => new Promise<string[]>((resolve) => {
    const opening = indexedDB.open('yak-outbox', 1);
    opening.onsuccess = () => {
        const reading = opening.result.transaction('unsent').objectStore('unsent').getAll();
        reading.onsuccess = () => {
            opening.result.close();
            resolve(reading.result.flatMap((kept: { messages: { text: string }[] }) => kept.messages.map(({ text }) => text)));
        };
    };
}));
