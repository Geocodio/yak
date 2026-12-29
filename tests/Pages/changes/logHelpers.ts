import { expect, type Page } from 'playwright/test';
import type { Yak } from '../support/yak.ts';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Json = any;
type LogEntry = { id: number; text: string; input?: string; output?: string | null };

export const overlay = (page: Page) => page.locator('[data-testid="transcript-overlay"]:visible');

/** What the server holds of a run's log: the pages as they were saved. `search` stands in for the server's whole-run search. */
export function serveLog(yak: Yak, hooks: { onRequest?: (sent: { path: string; query: Record<string, string> }) => Json | void | Promise<Json | void> } = {}): void {
    yak.answer('GET', /^\/threads\/thread01\/runs\/\d+\/log$/, async (sent) => {
        const early = await hooks.onRequest?.(sent);

        if (early !== undefined) {
            return early;
        }

        const first = yak.answers[sent.path];
        const second = yak.answers[`${sent.path}?cursor=99`];
        const everything: LogEntry[] = [...first.entries, ...(second?.entries ?? [])];
        const search = sent.query.search?.toLowerCase();

        if (search !== undefined && search !== '') {
            const matches = everything.filter((entry) => `${entry.text} ${entry.input ?? ''} ${entry.output ?? ''}`.toLowerCase().includes(search));

            return { json: { entries: matches.slice(0, 50), nextCursor: null } };
        }

        return { json: sent.query.cursor === '99' && second !== undefined ? second : first };
    });
}

/** Opens the full log from the button under the conversation. */
export async function openFullLog(page: Page): Promise<void> {
    await page.getByTestId('run-log-button').last().click();
    await expect(overlay(page)).toBeVisible();
    // The log ignores keys until the focus is inside it, which is a moment after it shows.
    await expect(page.getByTestId('transcript-close')).toBeFocused();
}

/** Where the open step sits: the log opens on this entry of the first run. */
export function openAt(entryId: number, runId = '1') {
    return (props: Json): void => {
        props.openLog = { runId, entryId };
    };
}

/** The page without the overlay: the log opens from the button under the conversation. */
export function closed(props: Json): void {
    props.openLog = null;
}
