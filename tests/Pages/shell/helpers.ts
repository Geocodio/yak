import { expect, type Page } from 'playwright/test';

/** Replaces window.open, so that a click that would open a tab can be seen without leaving the page. */
export async function recordWindowOpen(page: Page): Promise<() => Promise<string[]>> {
    const calls = await recordWindowOpenCalls(page);

    return async () => (await calls()).map(([url]) => new URL(url, 'http://yak.test').pathname);
}

/** Like `recordWindowOpen`, with every argument of each call: the address, the target and the features. */
export async function recordWindowOpenCalls(page: Page): Promise<() => Promise<string[][]>> {
    await page.evaluate(() => {
        const opened: string[][] = [];
        (window as unknown as { opened: string[][] }).opened = opened;
        window.open = (...args) => {
            opened.push(args.map(String));

            return null;
        };
    });

    return () => page.evaluate(() => (window as unknown as { opened: string[][] }).opened);
}

/** Closes the view menu with every submenu that is open. */
export async function closeViewMenu(page: Page): Promise<void> {
    await expect(async () => {
        await page.keyboard.press('Escape');
        await expect(page.getByTestId('thread-view-menu-menu')).toHaveCount(0, { timeout: 500 });
    }).toPass();
}

/** Picks a tab of the sidebar list, or a saved view with its test id. */
export async function pickThreadView(page: Page, view: string): Promise<void> {
    await page.getByTestId('thread-view-menu').click();
    await page.getByTestId(view.startsWith('thread-') ? view : `thread-filter-${view}`).click();
    await expect(page.getByTestId('thread-view-menu-menu')).toHaveCount(0);
}

/** Opens the values of one filter, such as `source`, in the sidebar's view menu. */
export async function openThreadFilter(page: Page, field: string): Promise<void> {
    await page.getByTestId('thread-view-menu').click();
    await page.getByTestId('view-filter').click();
    await page.getByTestId(`thread-filter-${field}`).click();
}

export async function pickThreadFilter(page: Page, field: string, value: string): Promise<void> {
    await openThreadFilter(page, field);
    await page.getByTestId(`thread-filter-${field}-${value}`).click();
    await closeViewMenu(page);
}

/** Opens a view that has no tab in the thread's header, from the menu of the thread. */
export async function openFromMenu(page: Page, view: 'files' | 'terminal' | 'agents' | 'review'): Promise<void> {
    await page.getByTestId('thread-menu').click();
    await page.getByTestId(`thread-menu-view-${view}`).click();
    await expect(page.getByTestId(`thread-dock-toggle-${view}`)).toHaveAttribute('aria-pressed', 'true');
}

/** Opens the command palette with its key. The search field is on the page before it has the focus, and a key pressed in between is lost. */
export async function openPalette(page: Page): Promise<void> {
    await page.keyboard.press('Meta+k');
    await expect(page.getByTestId('app-palette')).toBeFocused();
}

/** The palette's search answers with what the server saved for the query that is typed. */
export function answerPaletteSearch(yak: { answer: (method: string, path: string, answer: (sent: { query: Record<string, string> }) => { json: Json }) => void; answers: Record<string, Json> }): void {
    yak.answer('GET', '/palette/search', ({ query }) => ({ json: yak.answers[`/palette/search?query=${query.query}`] }));
}

/** A click that a person makes with a modifier key held, or with the middle button. Ctrl-click is a context menu on a Mac, so Shift stands in. */
export const modifierClicks = [
    { name: 'shift-click', options: { modifiers: ['Shift'] as 'Shift'[] } },
    { name: 'cmd-click', options: { modifiers: ['Meta'] as 'Meta'[] } },
    { name: 'middle-click', options: { button: 'middle' as const } },
];

type Json = any; // eslint-disable-line @typescript-eslint/no-explicit-any

/**
 * Answers the sidebar's list requests. `lists` is what the server sends for a filter; a request with picked sources or
 * starters gets `picked`, which the test builds to say what the server would hold back.
 */
export function answerThreadList(yak: { answer: (method: string, path: string, answer: (sent: { query: Record<string, string> }) => { json: Json }) => void }, lists: { everyone: Json; picked?: (sources: string[]) => Json }): void {
    yak.answer('GET', '/threads/list', ({ query }) => {
        const sources = Object.entries(query).filter(([key]) => key.startsWith('sources')).map(([, value]) => value);

        return { json: sources.length > 0 && lists.picked ? lists.picked(sources) : lists.everyone };
    });
}
