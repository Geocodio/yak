import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Locator, Page } from 'playwright/test';
import type { FileTreeResponse } from '@/types/thread-files';
import { as, expect, priya, type Yak } from '../support/yak.ts';

const root = join(import.meta.dirname, '../../..');
const notesScript = readFileSync(join(root, 'public/yak-notes.js'), 'utf8');

export const appOrigin = 'https://app.example.test';
export const cardSelector = '.cards article:nth-of-type(2) h3';
export const otherCardSelector = '.cards article:nth-of-type(1) h3';

/** What the server sends for a shared file with notes on: the notes script goes first in `<head>`, as in SharedFileController. A tall spacer gives it something to scroll. */
export function boardHtml(extraBody = '', hasNotesScript = true): string {
    const board = readFileSync(join(root, 'tests/Fixtures/shared-files/deal-board.html'), 'utf8').replace('</body>', `${extraBody}<div style="height: 3000px"></div></body>`);

    return hasNotesScript ? board.replace('<head>', `<head><script>${notesScript}</script>`) : board;
}

/** The running app: its page carries the notes script with the dashboard's origin, as the preview proxy writes it. */
export function appHtml(): string {
    const page = readFileSync(join(root, 'tests/Fixtures/app-notes/app.html'), 'utf8');

    return page.replace('__NOTES_SCRIPT__', `<script data-yak-parent="http://yak.test">${notesScript}</script>`);
}

/** The frames that the thread's Preview shows: the shared file (the current version, and the one before) and the running app. */
export function serveFrames(yak: Yak): void {
    // The version before is served as it is, without the notes script.
    yak.answer('GET', '/files/*/raw', (sent) => ({ body: boardHtml('', sent.query.notes === '1'), contentType: 'text/html' }));
    yak.answer('GET', `${appOrigin}/`, { body: appHtml(), contentType: 'text/html' });
    yak.answer('GET', `${appOrigin}/contacts/*`, { body: appHtml(), contentType: 'text/html' });
}

export const fileId = (yak: Yak): string => yak.props.sharedFiles[0].id;

/** Opens the saved team thread for one person, with its frames. */
export async function openTeam(yak: Yak, person?: Parameters<typeof as>[0], change?: (props: any) => void): Promise<void> {
    serveFrames(yak);
    await yak.open('thread/live/team', (props) => {
        if (person !== undefined) {
            as(person)(props);
        }
        change?.(props);
    });
}

/** Two people on the saved team thread: Jane in `yak`, Priya in the one that is returned. */
export async function twoPeople(yak: Yak, join: () => Promise<Yak>): Promise<Yak> {
    const other = await join();
    await openTeam(yak);
    await openTeam(other, priya);
    await expect(yak.page.getByTestId('thread-presence')).toHaveAttribute('aria-label', 'People here: Jane Cooper, Priya Shah');
    await expect(other.page.getByTestId('thread-presence')).toHaveAttribute('aria-label', 'People here: Priya Shah, Jane Cooper');

    return other;
}

export const dock = (page: Page): Locator => page.getByTestId('thread-dock');
export const frameOf = (page: Page) => page.frameLocator('[data-testid="output-frame"]');
export const chip = (page: Page): Locator => page.getByTestId('live-join-chip');
export const cursor = (page: Page): Locator => page.getByTestId('live-cursor');
export const draft = (page: Page): Locator => page.getByTestId('live-draft');
export const followChip = (page: Page): Locator => page.getByTestId('live-follow-chip');
export const pointerToggle = (page: Page): Locator => page.getByTestId('live-pointer-toggle');
/** A person's face in the header stack. */
export const face = (page: Page, personId: number): Locator => page.locator(`[data-testid="thread-presence"] [data-person-id="${personId}"]`);

export async function openPreview(page: Page): Promise<void> {
    await page.getByTestId('thread-dock-toggle-preview').click();
}

export async function pickTarget(page: Page, target: string): Promise<void> {
    await page.getByTestId('preview-target-picker').click();
    await page.getByTestId(`preview-target-${target}`).click();
}

/** Opens Preview on the shared file through the picker, as a person does. */
export async function openFile(yak: Yak): Promise<void> {
    await openPreview(yak.page);
    await pickTarget(yak.page, `file:${fileId(yak)}`);
    await expect(yak.page.getByTestId('shared-file-view')).toBeVisible();
    await expect(frameOf(yak.page).locator(cardSelector)).toBeVisible();
}

/** Opens Preview on the running app, which is its first target. */
export async function openApp(yak: Yak): Promise<void> {
    await openPreview(yak.page);
    await expect(frameOf(yak.page).locator('#marta')).toBeVisible();
}

export async function hoverCard(page: Page, selector = cardSelector): Promise<void> {
    await frameOf(page).locator(selector).hover();
}

export const whispersOf = (yak: Yak, event: string) => yak.live.whispers.filter((whisper) => whisper.event === event);

/** Types a note draft on the card of the shared file: note mode on, a click on the card, the text in the editor, not saved. */
export async function startDraft(page: Page, text: string): Promise<void> {
    const toggle = page.getByTestId('note-mode-toggle');

    if ((await toggle.getAttribute('aria-pressed')) !== 'true') {
        await toggle.click();
    }
    await frameOf(page).locator(cardSelector).click();
    await page.getByTestId('note-editor-body').fill(text);
}

/** The sandbox's source files: a listing and the content of each. */
export function serveSource(yak: Yak, files: Record<string, string> = { 'a.txt': 'one\ntwo\nthree\nfour\nfive\n' }): void {
    const tree: FileTreeResponse = { state: 'ready', root: '', changedPaths: [], addedPaths: [], entries: Object.entries(files).map(([path, content]) => ({ name: path, path, isDirectory: false, isWritable: true, size: content.length })) };
    yak.answer('GET', '/threads/thread01/files', { json: tree });
    yak.answer('GET', '/threads/thread01/files/content', (sent) => {
        const content = files[sent.query.path] ?? '';

        return { json: { state: 'ready', canEdit: true, path: sent.query.path, sha256: 'a'.repeat(64), size: content.length, isBinary: false, isTooLarge: false, content, headContent: null, language: 'text' } };
    });
}

/** The server saves a note and answers with it, as it does for a note on the shared file. */
export function answerNoteSaved(yak: Yak): void {
    yak.answer('POST', '/threads/thread01/notes', (sent) => {
        const [saved] = yak.answers['/threads/thread01/notes'].notes;

        return { json: { note: { ...saved, id: 2, number: 2, body: sent.body.body, anchor: { ...saved.anchor, ...sent.body.anchor } } } };
    });
}

/** Moves the pointer over the card until the check holds: the first moves can come before the frame reports its pointer. */
export async function pointAtCard(page: Page, check: () => Promise<void>, selector = cardSelector): Promise<void> {
    await expect(async () => {
        await hoverCard(page, otherCardSelector);
        await hoverCard(page, selector);
        await check();
    }).toPass();
}

/** Nothing of the live layer is on the page. */
export async function expectNoLiveLayer(page: Page): Promise<void> {
    for (const testId of ['live-join-chip', 'live-pointer-toggle', 'live-cursor', 'live-draft', 'live-follow-chip']) {
        await expect(page.getByTestId(testId)).toHaveCount(0);
    }
    await expect(page.locator('[data-followable]')).toHaveCount(0);
}

/** Counts the pointer reports that the frame sends to the page from now on. */
export async function countPointerReports(page: Page): Promise<() => Promise<number>> {
    await page.evaluate(() => {
        const counter = window as unknown as { __pointerReports: number };
        counter.__pointerReports = 0;
        window.addEventListener('message', (event) => {
            if (event.data?.type === 'yak.notes.pointer') {
                counter.__pointerReports++;
            }
        });
    });

    return () => page.evaluate(() => (window as unknown as { __pointerReports: number }).__pointerReports);
}

/** Lets the throttled sends of the live layer go out (they wait up to a quarter of a second). */
export async function flushLive(page: Page): Promise<void> {
    await page.clock.fastForward(1000);
}

export const changedPath = 'resources/js/board/DealCard.tsx';

/** Opens the Changed view of Files and makes one file the active one. */
export async function openChanges(page: Page, path = changedPath): Promise<void> {
    await page.getByTestId('thread-dock-toggle-files').click();
    await page.getByTestId(`changes-file-${path}`).locator('button').first().click();
    await expect(page.getByTestId('diff-line-new-22')).toBeVisible();
}

/** Selects lines 22 to 24 of the new side, opens the note box and types without saving. */
export async function startLinesDraft(page: Page, text: string): Promise<void> {
    await page.getByTestId('diff-line-new-22').click();
    await page.keyboard.down('Shift');
    await page.getByTestId('diff-line-new-24').click();
    await page.keyboard.up('Shift');
    await page.getByTestId('note-add-button').click();
    await page.getByTestId('note-editor-body').fill(text);
}

/** Opens the source file in Files and selects lines 3 to 4 with the keyboard, opens the note box and types. */
export async function startSourceDraft(page: Page, text: string): Promise<void> {
    const editor = page.locator('[data-testid="file-editor"] .cm-content');
    await editor.click();
    await editor.press('ControlOrMeta+Home');
    for (const key of ['ArrowDown', 'ArrowDown', 'Shift+ArrowDown', 'Shift+ArrowDown', 'Shift+End']) {
        await editor.press(key);
    }
    await page.getByTestId('note-add-button').click();
    await page.getByTestId('note-editor-body').fill(text);
}

/** Opens Files on the sandbox's source tree and the first file in it. */
export async function openSource(page: Page): Promise<void> {
    await page.getByTestId('thread-dock-toggle-files').click();
    await page.getByTestId('files-mode-everything').click();
    await page.getByTestId('files-tree-item').first().click();
    await expect(page.locator('[data-testid="file-editor"] .cm-content')).toContainText('three');
}

/** How far the shared file's frame is scrolled, from 0 (top) to 1 (end). */
export const scrollFraction = (page: Page): Promise<number> => frameOf(page).locator('body').evaluate(() => window.scrollY / (document.documentElement.scrollHeight - window.innerHeight));

export const scrollFrameTo = (page: Page, fraction: number): Promise<void> => frameOf(page).locator('body').evaluate((_, to) => window.scrollTo(0, to * (document.documentElement.scrollHeight - window.innerHeight)), fraction);
