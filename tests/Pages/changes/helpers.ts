import type { Page } from 'playwright/test';
import { expect, type Yak } from '../support/yak.ts';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Json = any;

/** The notes that the server holds for the open thread, as the page lists them. */
export function notesOf(yak: Yak): Json[] {
    return yak.answers['/threads/thread01/notes'].notes;
}

/** A note sent as JSON, or as a form with files: the note in `payload` and the names of the files. */
export function noteOf(sent: Json): { body: Json; fileNames: string[] } {
    if (typeof sent !== 'string') {
        return { body: sent, fileNames: [] };
    }

    const payload = /name="payload"\r\n\r\n(.*)\r\n/.exec(sent)?.[1] ?? '{}';

    return { body: JSON.parse(payload), fileNames: [...sent.matchAll(/name="attachments\[\]"; filename="([^"]+)"/g)].map((match) => match[1]) };
}

/**
 * The server's side of adding a note: it keeps the note on the list and answers with it. What it checks and stores is
 * the business of the notes feature tests.
 */
export function acceptNotes(yak: Yak): void {
    yak.answer('POST', '/threads/thread01/notes', ({ body: sent }) => {
        const notes = notesOf(yak);
        const { body, fileNames } = noteOf(sent);
        const attachments = fileNames.map((name, index) => ({ id: 900 + index, name, reference: null, url: '/favicon.svg', mimeType: 'image/png', size: 3, isImage: true, previewKind: 'image', downloadUrl: '/favicon.svg' }));
        const note = { id: notes.length + 1, number: notes.length + 1, state: 'ready', surface: body.surface, anchor: body.anchor, body: body.body, isMine: true, canEdit: true, author: null, sendKey: null, sentAt: null, answeredAt: null, outcome: null, outcomeSummary: null, createdAt: '2026-03-02T09:30:30+00:00', attachments };
        notes.push(note);

        return { status: 201, json: { note } };
    });
}

/** Opens the Files dock panel, which shows the diff. */
export async function openDiff(page: Page): Promise<void> {
    await page.getByTestId('thread-dock-toggle-files').click();
    await expect(page.getByTestId('changes-diff-viewer').first()).toBeVisible();
}

/** Selects the lines `from` to `to` on one side of a diff, with a click and a shift click. */
export async function selectDiffLines(page: Page, side: 'old' | 'new', from: number, to: number): Promise<void> {
    await page.getByTestId(`diff-line-${side}-${from}`).click();

    if (to !== from) {
        await page.getByTestId(`diff-line-${side}-${to}`).click({ modifiers: ['Shift'] });
    }
}
