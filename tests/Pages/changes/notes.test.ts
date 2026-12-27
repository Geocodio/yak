import { expect, test, type Yak } from '../support/yak.ts';
import { acceptNotes, noteOf, notesOf, openDiff, selectDiffLines } from './helpers.ts';

const tray = (page: import('playwright/test').Page) => page.getByTestId('notes-tray');

test('adds a note to a range of a diff and stores it with the lines it points at', async ({ yak, page }) => {
    await yak.open('thread/changes/notes');
    notesOf(yak).length = 0;
    acceptNotes(yak);
    await openDiff(page);

    await selectDiffLines(page, 'new', 22, 24);
    await page.getByTestId('note-add-button').click();
    await expect(page.getByTestId('note-editor')).toContainText('New note · lines 22 to 24');
    await page.getByTestId('note-editor-body').fill('Use the shared formatDate helper here.');
    await page.getByTestId('note-editor-save').click();

    await expect(page.getByTestId('note-editor')).toHaveCount(0);
    await page.getByTestId('note-pin').click();
    await expect(page.getByTestId('note-pin-bubble')).toContainText('Note 1 · lines 22 to 24');
    await expect(page.getByTestId('note-pin-bubble')).toContainText('Use the shared formatDate helper here.');
    const sent = await yak.waitForSent('POST', '/threads/thread01/notes');
    expect(sent.body).toMatchObject({ surface: 'code', body: 'Use the shared formatDate helper here.', anchor: { repo: 'acme/app', path: 'resources/js/board/DealCard.tsx', side: 'new', startLine: 22, endLine: 24, lines: ["const stamp = toLocaleDateString('en-US', {", "  month: 'short',", '});'] } });
});

test('attaches an image to a note and sends it with the note', async ({ yak, page }) => {
    await yak.open('thread/changes/notes');
    notesOf(yak).length = 0;
    acceptNotes(yak);
    await openDiff(page);

    await selectDiffLines(page, 'new', 22, 22);
    await page.getByTestId('note-add-button').click();
    const editor = page.getByTestId('note-editor');
    await editor.getByTestId('note-editor-body').fill('The avatar is cut off here.');
    await editor.getByTestId('attachment-input').setInputFiles({ name: 'avatar.png', mimeType: 'image/png', buffer: Buffer.from('png') });
    await expect(editor.getByTestId('draft-attachment')).toHaveCount(1);
    await editor.getByTestId('note-editor-save').click();

    await expect(editor).toHaveCount(0);
    const sent = await yak.waitForSent('POST', '/threads/thread01/notes');
    const { body, fileNames } = noteOf(sent.body);
    expect(body).toMatchObject({ surface: 'code', body: 'The avatar is cut off here.', anchor: { startLine: 22, endLine: 22 } });
    expect(fileNames).toEqual(['avatar.png']);
    await page.getByTestId('note-pin').click();
    await expect(page.getByTestId('note-pin-bubble').getByRole('img', { name: 'avatar.png' })).toBeVisible();
    await page.keyboard.press('Escape');
    await page.getByTestId('notes-tray-toggle').click();
    await expect(page.getByTestId('notes-list-files')).toContainText('1');
});

test.describe('a thread with a note on the list', () => {
    test.beforeEach(async ({ yak, page }) => {
        await yak.open('thread/changes/notes');
        acceptNotes(yak);
        await openDiff(page);
    });

    test('shows the tray with the count and the place of the ready notes, below which the review bar stays clear', async ({ page }) => {
        await expect(tray(page)).toContainText('1 note for Yak');
        await expect(tray(page)).toContainText('on DealCard.tsx');

        const gap = await page.evaluate(() => document.querySelector('[data-testid="changes-review-bar"]')!.getBoundingClientRect().top - document.querySelector('[data-testid="notes-tray"]')!.getBoundingClientRect().bottom);
        expect(gap).toBeGreaterThan(0);
    });

    test('sends the notes as one set and follows it', async ({ yak, page }) => {
        yak.answer('POST', '/threads/thread01/notes/send', ({ body }) => {
            notesOf(yak).forEach((note) => Object.assign(note, { state: 'sent', sendKey: body.send_key }));

            return { json: {} };
        });

        await page.getByTestId('notes-tray-send').click();

        const sent = await yak.waitForSent('POST', '/threads/thread01/notes/send');
        expect(sent.body.send_key).toMatch(/^[0-9a-f-]{36}$/);
        await expect(tray(page)).toHaveAttribute('data-tray-state', 'working');
        await expect(tray(page)).toContainText('Yak is working on 1 note');
    });
});

test('adds a note to a removed line on the old side', async ({ yak, page }) => {
    await yak.open('thread/changes/diff');
    yak.answers['/threads/thread01/notes'] = { notes: [], waitingSendKeys: [] };
    acceptNotes(yak);
    await openDiff(page);

    await selectDiffLines(page, 'old', 11, 11);
    await page.getByTestId('note-add-button').click();
    await page.getByTestId('note-editor-body').fill('Why was this removed?');
    await page.getByTestId('note-editor-save').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/notes');
    expect(sent.body.anchor).toMatchObject({ path: 'app/Format.php', side: 'old', startLine: 11, endLine: 11, lines: ['oldCall();'] });
});

test('sends one note now and leaves the others on the list', async ({ yak, page }) => {
    await yak.open('thread/changes/notes');
    acceptNotes(yak);
    yak.answer('POST', '/threads/thread01/notes/*/send-now', ({ body }) => {
        Object.assign(notesOf(yak).at(-1), { state: 'sent', sendKey: body.send_key });

        return { json: {} };
    });
    await openDiff(page);

    await selectDiffLines(page, 'new', 22, 24);
    await page.getByTestId('note-add-button').click();
    await expect(page.getByTestId('note-editor-save')).toHaveText('Add to list');
    await expect(page.getByTestId('note-editor-send-now')).toBeDisabled();
    await page.getByTestId('note-editor-body').fill('Use the shared formatDate helper here.');
    await page.getByTestId('note-editor-send-now').click();

    await expect(page.getByTestId('note-editor')).toHaveCount(0);
    const sent = await yak.waitForSent('POST', /^\/threads\/thread01\/notes\/\d+\/send-now$/);
    expect(sent.path).toBe('/threads/thread01/notes/2/send-now');
    expect(sent.body.send_key).toBeTruthy();
    await expect(tray(page)).toContainText('1 note');
    expect(notesOf(yak).map((note) => note.state)).toEqual(['ready', 'sent']);
});

test('keeps every pin beside the code, in split and unified view', async ({ yak, page }) => {
    await yak.open('thread/changes/notes');
    await openDiff(page);
    const isBesideTheCode = () => page.evaluate(() => [...document.querySelectorAll('[data-testid="note-pin"]')].every((pin) => {
        const column = pin.closest('[data-testid="diff-pin-column"]');

        return column !== null && pin.getBoundingClientRect().left >= column.previousElementSibling!.getBoundingClientRect().right - 0.5;
    }));

    await expect(page.getByTestId('note-pin')).toBeVisible();
    await expect.poll(() => isBesideTheCode()).toBe(true);

    await page.getByTestId('changes-mode-unified').click();

    await expect(page.getByTestId('note-pin')).toBeVisible();
    await expect.poll(() => isBesideTheCode()).toBe(true);
});

test('keeps the Add note button inside the diff', async ({ yak, page }) => {
    await yak.open('thread/changes/diff');
    yak.answer('GET', '/threads/thread01/notes', { json: { notes: [], waitingSendKeys: [] } });
    await openDiff(page);

    await selectDiffLines(page, 'new', 22, 24);

    await expect(page.getByTestId('note-add-button')).toBeVisible();
    const margin = await page.evaluate(() => document.querySelector('[data-testid="changes-diff-viewer"]')!.getBoundingClientRect().right - document.querySelector('[data-testid="note-add-button"]')!.getBoundingClientRect().right);
    expect(margin).toBeGreaterThanOrEqual(8);
});

test('cancels a draft with Escape without storing anything', async ({ yak, page }) => {
    await yak.open('thread/changes/diff');
    yak.answer('GET', '/threads/thread01/notes', { json: { notes: [], waitingSendKeys: [] } });
    await openDiff(page);

    await selectDiffLines(page, 'new', 22, 22);
    await page.getByTestId('note-add-button').click();
    await page.getByTestId('note-editor-body').fill('Never mind.');
    await page.getByTestId('note-editor-body').press('Escape');

    await expect(page.getByTestId('note-editor')).toHaveCount(0);
    await expect(page.getByTestId('note-add-button')).toHaveCount(0);
    expect(yak.sentTo('POST', '/threads/thread01/notes')).toHaveLength(0);
});

test('offers no selection on the diff of a context repository', async ({ yak, page }) => {
    await yak.open('thread/changes/context');
    yak.answer('GET', '/threads/thread01/notes', { json: { notes: [], waitingSendKeys: [] } });
    await openDiff(page);
    await expect(page.locator('[data-testid^="diff-line-"]').first()).toBeVisible();

    await page.getByTestId('changes-tab-acme/docs').click();

    await expect(page.getByTestId('changes-diff-viewer')).toBeVisible();
    await expect(page.locator('[data-testid^="diff-line-"]')).toHaveCount(0);
});

test('offers no selection on a closed thread', async ({ yak, page }) => {
    await yak.open('thread/changes/diff', (props) => {
        props.thread.status = 'closed';
    });
    yak.answer('GET', '/threads/thread01/notes', { json: { notes: [], waitingSendKeys: [] } });
    await page.getByTestId('thread-dock-toggle-files').click();

    await expect(page.getByTestId('changes-diff-viewer').first()).toBeVisible();
    await expect(page.locator('[data-testid^="diff-line-"]')).toHaveCount(0);
});

test('shows no tray in a thread without notes and asks for the notes only once the dock opens', async ({ yak, page }) => {
    await yak.open('thread/changes/diff');
    yak.answer('GET', '/threads/thread01/notes', { json: { notes: [], waitingSendKeys: [] } });
    await expect(page.getByTestId('thread-dock-toggle-files')).toBeVisible();
    expect(yak.sentTo('GET', '/threads/thread01/notes')).toHaveLength(0);

    await openDiff(page);

    await yak.waitForSent('GET', '/threads/thread01/notes');
    expect(yak.sentTo('GET', '/threads/thread01/notes')).toHaveLength(1);
    await expect(tray(page)).toHaveCount(0);
});

test('says the notes of a set wait in the queue', async ({ yak, page }) => {
    yak.answer('GET', '/threads/thread01/notes', () => {
        const answer = yak.answers['/threads/thread01/notes'];

        return { json: { ...answer, waitingSendKeys: [answer.notes[0].sendKey] } };
    });
    await yak.open('thread/changes/notes-sent');

    await openDiff(page);

    await expect(tray(page)).toHaveAttribute('data-tray-state', 'waiting');
    await expect(tray(page)).toContainText('2 notes wait in the queue');
});

test('says the notes are done for a moment when Yak finishes, waits while someone points at it, and leaves', async ({ yak, page }) => {
    await yak.open('thread/changes/notes-sent');
    await openDiff(page);
    await expect(tray(page)).toHaveAttribute('data-tray-state', /working|waiting/);

    await finishNotes(yak);
    await expect(tray(page)).toContainText('2 notes done');

    await tray(page).hover();
    await page.clock.runFor(10_000);
    await expect(tray(page)).toContainText('2 notes done');

    await page.mouse.move(0, 0);
    await page.clock.runFor(4_100);
    await expect(tray(page)).toHaveAttribute('data-leaving', 'true');
    await page.clock.runFor(300);
    await expect(tray(page)).toHaveCount(0);
});

/** Yak answers every note of the thread, and the page hears of it. */
async function finishNotes(yak: Yak): Promise<void> {
    notesOf(yak).forEach((note) => Object.assign(note, { state: 'done', outcome: 'done', answeredAt: '2026-03-02T09:32:00+00:00' }));
    yak.append('notes.changed', {});
    await expect(tray(yak.page)).toHaveAttribute('data-tray-state', 'done');
}

test('leaves after the notes were sent with the keyboard', async ({ yak, page }) => {
    await yak.open('thread/changes/notes');
    yak.answer('POST', '/threads/thread01/notes/send', ({ body }) => {
        notesOf(yak).forEach((note) => Object.assign(note, { state: 'sent', sendKey: body.send_key }));

        return { json: {} };
    });
    await openDiff(page);
    await page.getByTestId('notes-tray-toggle').focus();
    await page.keyboard.press('Tab');
    await expect(page.getByTestId('notes-tray-send')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(tray(page)).toHaveAttribute('data-tray-state', 'working');
    await finishNotes(yak);

    await page.clock.runFor(4_500);

    await expect(tray(page)).toHaveCount(0);
});

test('leaves after Esc closes the list under the pointer', async ({ yak, page }) => {
    await yak.open('thread/changes/notes-sent');
    await openDiff(page);
    await finishNotes(yak);
    await page.getByTestId('notes-tray-toggle').click();
    await page.getByTestId('notes-list-row').first().hover();
    await page.keyboard.press('Escape');
    await page.clock.runFor(200);
    await expect(page.getByTestId('notes-list')).toHaveCount(0);
    await expect.poll(() => tray(page).evaluate((pill) => pill.parentElement!.matches(':hover'))).toBe(false);

    await page.clock.runFor(4_500);

    await expect(tray(page)).toHaveCount(0);
});

test('keeps the focus on the tray when Esc closes a list that was opened with the keyboard', async ({ yak, page }) => {
    await yak.open('thread/changes/notes-sent');
    await openDiff(page);
    await finishNotes(yak);
    const toggle = page.getByTestId('notes-tray-toggle');
    await toggle.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('notes-list')).toBeVisible();
    await page.keyboard.press('Escape');
    await page.clock.runFor(200);
    await expect(page.getByTestId('notes-list')).toHaveCount(0);

    await page.clock.runFor(4_500);

    await expect(toggle).toBeFocused();
});

test('marks a pin whose lines Claude rewrote as outdated', async ({ yak, page }) => {
    await yak.open('thread/changes/notes');
    notesOf(yak)[0].state = 'outdated';
    await openDiff(page);

    await expect(page.getByTestId('note-pin')).toHaveAttribute('data-note-state', 'outdated');
});

test.describe('notes that Claude has answered', () => {
    test.beforeEach(async ({ yak }) => {
        await yak.open('thread/changes/notes-settled');
    });

    test('shows each pin outcome when Claude is done', async ({ page }) => {
        await openDiff(page);

        await page.locator('[data-testid="note-pin"][data-note-number="1"]').click();
        await expect(page.getByTestId('note-pin-bubble')).toContainText('Done by Yak');
        await expect(page.getByTestId('note-pin-bubble')).toContainText('Used the helper.');
        // The open bubble covers the pin a few lines below it.
        await page.locator('[data-testid="note-pin"][data-note-number="1"]').click();
        await expect(page.getByTestId('note-pin-bubble')).toHaveCount(0);
        await page.locator('[data-testid="note-pin"][data-note-number="2"]').click();
        await expect(page.getByTestId('note-pin-bubble')).toContainText('Not done by Yak');
        await expect(page.getByTestId('note-pin-bubble')).toContainText('The name is public API.');
    });

    test('shows no tray for notes that were answered before the page opened', async ({ page }) => {
        await openDiff(page);

        await expect(page.locator('[data-testid="note-pin"][data-note-number="1"]')).toBeVisible();
        await expect(tray(page)).toHaveCount(0);
    });

    test('marks each row of the note set in the conversation as answered', async ({ page }) => {
        await expect(page.locator('[data-testid="note-set-row"][data-note-number="1"] [data-testid="note-mini"][data-done="true"]')).toBeVisible();
        await expect(page.locator('[data-testid="note-set-row"][data-note-number="2"] [data-testid="note-mini"][data-done="true"]')).toBeVisible();
        await expect(page.locator('[data-testid="note-set-row"][data-note-number="2"]')).toContainText('Not done: The name is public API.');
    });

    test('with a teammate, shows the author name and colour of a note', async ({ page }) => {
        await openDiff(page);

        await expect(page.locator('[data-testid="note-pin"][data-note-number="1"][data-person-colour]')).toBeVisible();
        await expect(page.getByTitle('asked by Sam')).toHaveAttribute('data-testid', 'note-mark');
        await expect(page.getByTitle('asked by Sam')).toHaveAttribute('data-person-colour', /.+/);
        await expect(page.getByTestId('note-set-card').locator('[data-person-colour]').first()).toBeVisible();
        await page.locator('[data-testid="note-pin"][data-note-number="1"]').click();
        await expect(page.getByTestId('note-pin-bubble')).toContainText('Sam');
    });
});

test('alone, numbers the notes and draws them neutral', async ({ yak, page }) => {
    await yak.open('thread/changes/notes-settled', (props) => {
        props.thread.sharedWorkStartedAt = null;
        props.messages.forEach((message) => message.noteSet?.notes.forEach((note) => (note.author = null)));
    });
    notesOf(yak).forEach((note) => (note.author = null));
    await openDiff(page);

    await expect(page.locator('[data-testid="note-pin"][data-note-number="1"]')).toBeVisible();
    await expect(page.getByTitle('from note 1')).toHaveAttribute('data-testid', 'note-mark');
    await expect(page.locator('[data-testid="note-pin"][data-person-colour], [data-testid="note-mark"][data-person-colour], [data-testid="note-mini"][data-person-colour], [data-testid="note-set-card"] [data-person-colour]')).toHaveCount(0);
    await page.locator('[data-testid="note-pin"][data-note-number="1"]').click();
    await expect(page.getByTestId('note-pin-bubble')).toContainText('Note 1 · lines 22 to 24');
    await expect(page.getByTestId('note-pin-bubble')).not.toContainText('Sam');
    await expect(page.getByTestId('note-set-card')).not.toContainText('Sam');
    await expect(page.getByText('asked by')).toHaveCount(0);
});

test('lists the sent notes in the conversation', async ({ yak, page }) => {
    await yak.open('thread/changes/notes-sent');

    await expect(page.getByTestId('note-set-card')).toContainText('2 notes for Yak');
    await expect(page.getByTestId('note-set-card')).toContainText('DealCard.tsx, lines 22 to 24');
    await expect(page.getByTestId('note-set-card')).toContainText('Use the shared helper.');
    await expect(page.getByTestId('note-set-show-pin').first()).toBeVisible();
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('reads well in the embed: the note set has no jump to a pin', async ({ yak, page }) => {
        await yak.open('thread/changes/notes-sent', (props) => {
            props.embed = { bridge: 1 };
        });

        await expect(page.getByTestId('note-set-card')).toContainText('2 notes for Yak');
        await expect(page.getByTestId('note-set-show-pin')).toHaveCount(0);
    });
});
