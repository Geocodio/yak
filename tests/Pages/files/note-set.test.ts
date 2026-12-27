import { expect, savedPage, test } from '../support/yak.ts';
import { answerNoteStore, appOrigin, boardHtml, frameOf, serveFrames } from './helpers.ts';

test.beforeEach(({ yak }) => {
    serveFrames(yak);
    answerNoteStore(yak);
});

const showPin = (page: import('playwright/test').Page, number: number) =>
    page.locator(`[data-testid="note-set-row"][data-note-number="${number}"] [data-testid="note-set-show-pin"]`);

test('names the running app and the file in the note set, and jumps from Show pin to the pin on the shared file', async ({ yak, page }) => {
    // The note sits on an element far down the board: showing its pin scrolls the frame to it.
    const notes = savedPage('thread/files/note-set').answers!['/threads/thread01/notes'];
    Object.assign(notes.notes[0].anchor, { selector: '.deep', tag: 'p', text: 'Deep element' });
    yak.answer('GET', '/threads/thread01/notes', { json: notes });
    serveFrames(yak, { board: boardHtml('<p class="deep" style="margin-top: 1500px">Deep element</p>') });
    await yak.open('thread/files/note-set');
    const card = page.getByTestId('note-set-card');
    await expect(card).toContainText('Running app · “Call with Marta Visser”');
    await expect(card).toContainText('board.html · “Meridian Clinics”');

    await card.hover();
    await showPin(page, 1).click();

    await expect(page.getByTestId('shared-file-view')).toBeVisible();
    await expect(page.getByTestId('note-pin-bubble')).toContainText('Make this card wider.');
    await expect.poll(() => frameOf(page).locator('body').evaluate(() => window.scrollY)).toBeGreaterThan(1000);
});

test('jumps from Show pin to the pin on the running app', async ({ yak, page }) => {
    // The send woke the sandbox; by now the dev server answers again.
    yak.answer('GET', '/threads/thread01/preview/status', { json: { state: 'ready', steps: [], log: [], error: null, url: `${appOrigin}/` } });
    await yak.open('thread/files/note-set', (props) => {
        props.thread.preview.state = props.thread.preview.targets[0].state = 'ready';
        props.thread.preview.targets[0].url = `${appOrigin}/`;
    });
    await page.getByTestId('note-set-card').hover();

    await showPin(page, 2).click();

    await expect(page.getByTestId('app-preview-view')).toBeVisible();
    await expect(page.getByTestId('note-pin-bubble')).toContainText('Add the call date here.');
});

test('shows the picture link on the conversation row once the picture exists, with the preview stopped', async ({ yak, page }) => {
    const notes = savedPage('thread/files/note-set').answers!['/threads/thread01/notes'];
    notes.notes[1].anchor.screenshotUrl = 'https://yak.test/task-attachments/7?expires=1&signature=abc';
    yak.answer('GET', '/threads/thread01/notes', { json: notes });
    await yak.open('thread/files/note-set', (props) => void (props.thread.sandboxState = 'stopped'));

    const link = page.locator('[data-testid="note-set-row"][data-note-number="2"] [data-testid="note-set-screenshot"]');
    await expect(link).toContainText('Screenshot');
    await expect(link).toHaveAttribute('href', /task-attachments\/7\?expires=1&signature=/);
    await expect(page.locator('[data-testid="note-set-row"][data-note-number="1"] [data-testid="note-set-screenshot"]')).toHaveCount(0);
});

test('shows neither the tray nor the idle hint over a shared file whose notes were answered before', async ({ yak, page }) => {
    const notes = savedPage('thread/files/note-set').answers!['/threads/thread01/notes'];
    notes.notes.forEach((note: { state: string; outcome: string }) => Object.assign(note, { state: 'done', outcome: 'done' }));
    yak.answer('GET', '/threads/thread01/notes', { json: { ...notes, waitingSendKeys: [] } });
    await yak.open('thread/files/note-set');
    await page.getByTestId('note-set-card').hover();
    await showPin(page, 1).click();

    await expect(page.getByTestId('note-pin-bubble')).toContainText('Done by Yak');
    await expect(page.getByTestId('notes-tray')).toHaveCount(0);
    await expect(page.getByTestId('notes-hint')).toHaveCount(0);
});
