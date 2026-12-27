import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';
import { notesOf, openDiff } from './helpers.ts';

const axe = readFileSync(join(import.meta.dirname, '../../../vendor/pestphp/pest-plugin-browser/resources/js/axe.min.js'), 'utf8');
const list = (page: Page) => page.getByTestId('notes-list');
const row = (page: Page, number: number) => list(page).locator(`[data-testid="notes-list-row"][data-note-number="${number}"]`);

test.describe('the list of the notes on the tray', () => {
    test.beforeEach(async ({ yak, page }) => {
        await yak.open('thread/changes/notes');
        const first = notesOf(yak)[0];
        notesOf(yak).push({ ...first, id: 2, number: 2, body: 'Rename this to formatShortDate.', anchor: { ...first.anchor, path: 'app/Format.php', startLine: 5, endLine: 5, lines: ['function short()'] } });
        yak.answer('PATCH', '/threads/thread01/notes/*', ({ body }) => ({ json: { note: { ...notesOf(yak)[1], body: body.body } } }));
        yak.answer('DELETE', '/threads/thread01/notes/*', () => ({ status: 204 }));
        yak.answer('POST', '/threads/thread01/notes/*/restore', () => ({ status: 201, json: { note: notesOf(yak)[1] } }));
        await openDiff(page);
    });

    test('opens from the tray with the notes grouped by place, and Esc or a click outside closes it', async ({ page }) => {
        await expect(page.getByTestId('notes-tray')).toContainText('1 on DealCard.tsx, 1 on Format.php');

        await page.getByTestId('notes-tray-toggle').click();
        await expect(page.getByTestId('notes-tray-toggle')).toHaveAttribute('aria-expanded', 'true');
        await expect(list(page).getByTestId('notes-list-group')).toHaveCount(2);
        await expect(row(page, 1)).toContainText('Use the shared formatDate helper here.');
        await expect(row(page, 1)).toContainText('Lines 22 to 24');
        await expect(row(page, 2)).toContainText('Rename this to formatShortDate.');

        await page.keyboard.press('Escape');
        await expect(list(page)).toHaveCount(0);

        await page.getByTestId('notes-tray-toggle').click();
        await expect(list(page)).toBeVisible();
        await page.mouse.click(5, 5);
        await expect(list(page)).toHaveCount(0);
    });

    test('the open list has no serious accessibility faults in light and dark (contrast is off, as for every page)', async ({ page }) => {
        await page.getByTestId('notes-tray-toggle').click();
        await expect(list(page)).toBeVisible();

        for (const colorScheme of ['light', 'dark'] as const) {
            await page.emulateMedia({ colorScheme });
            await page.evaluate(axe);
            const faults = await page.evaluate(async () => {
                const { violations } = await (window as unknown as { axe: { run: (root: Element, options: object) => Promise<{ violations: { id: string; impact: string }[] }> } }).axe.run(document.querySelector('[data-testid="notes-list"]')!, { rules: { 'color-contrast': { enabled: false } } });

                return violations.filter(({ impact }) => ['serious', 'critical'].includes(impact)).map(({ id }) => id);
            });
            expect(faults, colorScheme).toEqual([]);
        }
    });

    test('opens again when the tray is clicked while the list folds away', async ({ page }) => {
        await page.getByTestId('notes-tray-toggle').click();
        await expect(list(page)).toBeVisible();
        await page.getByTestId('notes-tray-toggle').click();
        await page.getByTestId('notes-tray-toggle').click();

        await expect(page.getByTestId('notes-tray-toggle')).toHaveAttribute('aria-expanded', 'true');
        await page.clock.runFor(500);
        await expect(list(page)).toBeVisible();
    });

    test('edits a note in place', async ({ yak, page }) => {
        await page.getByTestId('notes-tray-toggle').click();
        await row(page, 2).hover();
        await row(page, 2).getByTestId('notes-list-edit').click();
        await row(page, 2).getByTestId('note-editor-body').fill('Rename it to formatShort.');
        await row(page, 2).getByTestId('note-editor-save').click();

        const sent = await yak.waitForSent('PATCH', '/threads/thread01/notes/2');
        expect(sent.body).toEqual({ body: 'Rename it to formatShort.' });
        await expect(row(page, 2)).toContainText('Rename it to formatShort.');
        await expect(row(page, 2).getByTestId('note-editor')).toHaveCount(0);
    });

    test('removes a note at once, with an Undo that puts it back until the undo time is over', async ({ yak, page }) => {
        await page.getByTestId('notes-tray-toggle').click();
        await row(page, 2).getByTestId('notes-list-remove').click();

        await expect(row(page, 2)).toHaveCount(0);
        await yak.waitForSent('DELETE', '/threads/thread01/notes/2');
        await expect(page.getByTestId('notes-list-undo')).toContainText('Note 2 removed');
        await expect(page.getByTestId('notes-tray')).toContainText('1 note for Yak');

        await page.getByTestId('notes-undo').click();
        await yak.waitForSent('POST', '/threads/thread01/notes/2/restore');
        await expect(row(page, 2)).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(list(page)).toHaveCount(0);
        await page.getByTestId('notes-tray-toggle').click();
        await expect(page.getByTestId('notes-tray')).toContainText('2 notes for Yak');

        await row(page, 2).getByTestId('notes-list-remove').click();
        await expect(row(page, 2)).toHaveCount(0);
        await page.clock.runFor(6_500);
        await expect(page.getByTestId('notes-list-undo')).toHaveCount(0);
        expect(yak.sentTo('DELETE', '/threads/thread01/notes/2')).toHaveLength(2);
        expect(yak.sentTo('POST', '/threads/thread01/notes/2/restore')).toHaveLength(1);
    });

    test('an emptied tray forgets its open list, so a note that comes back does not open it', async ({ page }) => {
        await page.getByTestId('notes-tray-toggle').click();
        await row(page, 1).getByTestId('notes-list-remove').click();
        await expect(row(page, 1)).toHaveCount(0);
        await row(page, 2).getByTestId('notes-list-remove').click();
        await expect(page.getByTestId('notes-tray')).toHaveAttribute('data-tray-state', 'removed');

        await page.getByTestId('notes-undo').click();

        await expect(page.getByTestId('notes-tray')).toContainText('1 note for Yak');
        await expect(page.getByTestId('notes-tray-toggle')).toHaveAttribute('aria-expanded', 'false');
        await expect(list(page)).toHaveCount(0);
    });

    test('shows a note where it was left and closes the list', async ({ page }) => {
        await page.getByTestId('notes-tray-toggle').click();
        await row(page, 2).getByTestId('notes-list-show').click();

        await expect(list(page)).toHaveCount(0);
        await expect(page.getByTestId('notes-tray')).toContainText('1 on this file');
    });

    test('names the file on screen as this file, and not a file on the hidden side of Files', async ({ yak, page }) => {
        yak.answer('GET', '/threads/thread01/files', () => ({ json: { state: 'ready', entries: [{ name: 'a.txt', path: 'a.txt', isDirectory: false, isWritable: true, size: 4 }], root: '/workspace', changedPaths: [], addedPaths: [] } }));
        yak.answer('GET', '/threads/thread01/files/content', () => ({ json: { state: 'ready', canEdit: true, path: 'a.txt', sha256: 'a', size: 4, isBinary: false, isTooLarge: false, content: 'one\n', headContent: null, language: 'text' } }));
        await page.getByTestId('changes-file-resources/js/board/DealCard.tsx').locator('button').first().click();
        await expect(page.getByTestId('notes-tray')).toContainText('1 on this file, 1 on Format.php');

        await page.getByTestId('files-mode-everything').click();
        await expect(page.getByTestId('notes-tray')).toContainText('1 on DealCard.tsx, 1 on Format.php');

        await page.getByTestId('files-tree-item').click();
        await expect(page.getByTestId('notes-tray')).toContainText('1 on DealCard.tsx, 1 on Format.php');
        await page.getByTestId('files-mode-changed').click();
        await expect(page.getByTestId('notes-tray')).toContainText('1 on this file, 1 on Format.php');
    });
});

test('lists how Yak answered each note of a set that just finished, without edit or remove, for as long as the list is open', async ({ yak, page }) => {
    await yak.open('thread/changes/notes-settled', undefined, undefined, (saved) => {
        saved.answers!['/threads/thread01/notes'].notes.forEach((note: { state: string }) => (note.state = 'sent'));
    });
    await openDiff(page);
    await expect(page.getByTestId('notes-tray')).toHaveAttribute('data-tray-state', /working|waiting/);
    notesOf(yak).forEach((note) => (note.state = 'done'));
    yak.append('notes.changed', {});
    await expect(page.getByTestId('notes-tray')).toHaveAttribute('data-tray-state', 'done');

    await page.getByTestId('notes-tray-toggle').click();
    await page.mouse.move(0, 0);
    await page.clock.runFor(10_000);
    await expect(list(page).getByTestId('notes-list-outcome')).toHaveText(['Used the helper.', 'The name is public API.']);
    await expect(list(page).getByTestId('notes-list-edit')).toHaveCount(0);
});

test('removing the last unsent note next to a set Yak works on does not reopen the list when Undo is over', async ({ yak, page }) => {
    await yak.open('thread/changes/notes-settled', undefined, undefined, (saved) => {
        const notes = saved.answers!['/threads/thread01/notes'].notes;
        notes.forEach((note: { state: string }) => (note.state = 'sent'));
        notes.push({ ...notes[0], id: 9, number: 9, state: 'ready', body: 'One more thing.', isMine: true, canEdit: true, sendKey: null, sentAt: null, answeredAt: null, outcome: null, outcomeSummary: null });
    });
    yak.answer('DELETE', '/threads/thread01/notes/*', () => ({ status: 204 }));
    await openDiff(page);

    await page.getByTestId('notes-tray-toggle').click();
    await row(page, 9).getByTestId('notes-list-remove').click();
    await expect(page.getByTestId('notes-tray')).toHaveAttribute('data-tray-state', 'removed');

    await page.clock.runFor(6_500);

    await expect(page.getByTestId('notes-tray-toggle')).toHaveAttribute('aria-expanded', 'false');
    await expect(list(page)).toHaveCount(0);
});
