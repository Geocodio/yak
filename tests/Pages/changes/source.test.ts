import type { Page } from 'playwright/test';
import { openFromMenu } from '../shell/helpers.ts';
import { expect, test, type Yak } from '../support/yak.ts';
import { acceptNotes, notesOf } from './helpers.ts';

/** Opens the saved thread with a file in its sandbox and shows that file in the editor. */
async function openFile(yak: Yak, page: Page, withNote: boolean): Promise<void> {
    await yak.open('thread/changes/source');
    yak.answer('GET', '/threads/thread01/files', () => ({ json: yak.answers['/threads/thread01/files?scope=repo&path='] }));
    yak.answer('GET', '/threads/thread01/files/content', () => ({ json: yak.answers['/threads/thread01/files/content?scope=repo&path=a.txt'] }));

    if (!withNote) {
        notesOf(yak).length = 0;
    }

    acceptNotes(yak);
    await openFromMenu(page, 'files');
    await page.getByTestId('files-tree-item').click();
    await expect(page.getByTestId('file-editor').locator('.cm-content')).toContainText('three');
}

test('adds a note to a range of a source file', async ({ yak, page }) => {
    await openFile(yak, page, false);

    await page.getByTestId('file-editor').locator('.cm-content').click();
    await page.keyboard.press('ControlOrMeta+Home');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Shift+ArrowDown');
    await page.keyboard.press('Shift+ArrowDown');
    await page.keyboard.press('Shift+End');
    await page.getByTestId('note-add-button').click();
    await expect(page.getByTestId('note-editor')).toContainText('New note · lines 3 to 5');
    await page.getByTestId('note-editor-body').fill('Make these a list.');
    await page.getByTestId('note-editor-save').click();

    await expect(page.locator('[data-testid="note-pin"][data-note-number="1"][data-note-line="3"]')).toBeVisible();
    const sent = await yak.waitForSent('POST', '/threads/thread01/notes');
    expect(sent.body.anchor).toMatchObject({ repo: 'acme/app', path: 'a.txt', side: 'file', startLine: 3, endLine: 5, lines: ['three', 'four', 'five'] });
});

test('shows a note made on the diff in the editor too, and moves its pin with the line when the person types above it', async ({ yak, page }) => {
    await openFile(yak, page, true);

    await expect(page.locator('[data-testid="note-pin"][data-note-number="1"][data-note-line="4"]')).toBeVisible();
    await expect(page.getByTestId('note-range')).toBeVisible();

    await page.getByTestId('file-editor').locator('.cm-content').click();
    await page.keyboard.press('ControlOrMeta+Home');
    await page.keyboard.press('Enter');
    await page.keyboard.press('Enter');

    await expect(page.locator('[data-testid="note-pin"][data-note-line="6"]')).toBeVisible();
    await expect(page.locator('[data-testid="note-pin"][data-note-line="4"]')).toHaveCount(0);
});
