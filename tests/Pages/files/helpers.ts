import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { expect, type Page } from 'playwright/test';
import { savedPage, type Yak } from '../support/yak.ts';

const root = join(import.meta.dirname, '../../..');
const notesScript = readFileSync(join(root, 'public/yak-notes.js'), 'utf8');
const boardFixture = readFileSync(join(root, 'tests/Fixtures/shared-files/deal-board.html'), 'utf8');
const appFixture = readFileSync(join(root, 'tests/Fixtures/app-notes/app.html'), 'utf8');

/** The preview address of the saved thread, where the running app is framed. */
export const appOrigin = 'https://t-acmeapp01.yak.example.com';
export const previewTab = '/threads/thread01#panel=preview';
/** The element that the page tests pin notes on: the second card of the board. */
export const boardCard = '.cards article:nth-of-type(2) h3';

/** The board page as the server serves it with notes: the notes script goes first in head, as an inline script. A tall filler gives it something to scroll. */
export function boardHtml(extraBody = ''): string {
    return boardFixture.replace('<head>', `<head><script>${notesScript}</script>`).replace('</body>', `${extraBody}<div style="height: 3000px"></div></body>`);
}

/** The app as its preview serves it: the notes script is a tag with the address of the dashboard. `withScript` false is an app whose policy keeps the tag out. */
export function appHtml(withScript = true): string {
    const tag = withScript ? '<script src="/yak-notes.js" data-yak-parent="http://yak.test" defer></script>' : '';

    return appFixture.replace('__NOTES_SCRIPT__', tag);
}

/** The server answers with the board for every version of the shared file and with the app for the preview address. */
export function serveFrames(yak: Yak, { board = boardHtml(), app = appHtml() }: { board?: string; app?: string } = {}): void {
    yak.answer('GET', '/files/*/raw', { body: board, contentType: 'text/html' });
    yak.answer('GET', `${appOrigin}/yak-notes.js`, { body: notesScript, contentType: 'text/javascript' });
    yak.answer('GET', `${appOrigin}/`, { body: app, contentType: 'text/html' });
    yak.answer('GET', `${appOrigin}/contacts/northwind`, { body: app, contentType: 'text/html' });
}

/** The note that the server stores and sends back, in the shape of the saved notes. */
export function answerNoteStore(yak: Yak): void {
    yak.answer('POST', '/threads/thread01/notes', ({ body }) => {
        const notes = yak.answers['/threads/thread01/notes'].notes;
        const template = savedPage('thread/files/preview').answers?.['/threads/thread01/notes'].notes[0];
        const note = { ...template, id: notes.length + 10, number: notes.length + 1, state: 'ready', surface: body.surface, anchor: body.anchor, body: body.body };
        notes.push(note);

        return { status: 201, json: { note } };
    });
}

export function frameOf(page: Page) {
    return page.frameLocator('[data-testid="output-frame"]');
}

/** Opens the Preview tab on the file that the picker offers by name. */
export async function openSharedFile(page: Page, name = 'board.html'): Promise<void> {
    await page.getByTestId('preview-target-picker').click();
    await page.getByTestId('preview-target-menu').getByText(name).click();
    await expect(page.getByTestId('shared-file-view')).toBeVisible();
}

/** Turns on note mode and picks the card in the frame: the editor opens. */
export async function pickCard(page: Page, selector = boardCard): Promise<void> {
    await page.getByTestId('note-mode-toggle').click();
    await frameOf(page).locator(selector).click();
    await expect(page.getByTestId('note-editor')).toBeVisible();
}

/** Opens the notes tray's list and shows one note from it, as a person does. */
export async function showFromList(page: Page, number: number): Promise<void> {
    await page.getByTestId('notes-tray-toggle').click();
    await page.getByTestId('notes-list').locator(`[data-testid="notes-list-row"][data-note-number="${number}"]`).getByTestId('notes-list-show').click();
}

/** Picks an option of a console-ui select by its label and the option's name. */
export async function choose(page: Page, label: string, option: string): Promise<void> {
    await page.getByLabel(label, { exact: true }).click();
    await page.getByRole('option', { name: option, exact: true }).click();
}

/** Opens the response history menu and picks the response with this id. */
export async function pickResponse(page: Page, id: string): Promise<void> {
    await page.getByLabel('Response shown').click();
    await page.getByTestId(`api-response-option-${id}`).click();
}
