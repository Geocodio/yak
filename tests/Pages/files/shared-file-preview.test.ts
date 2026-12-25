import { as, expect, jane, test } from '../support/yak.ts';
import { answerNoteStore, boardCard, boardHtml, frameOf, openSharedFile, pickCard, previewTab, serveFrames, showFromList } from './helpers.ts';
import type { SharedFile } from '@/types/threads';

test.beforeEach(({ yak }) => {
    serveFrames(yak);
    answerNoteStore(yak);
});

test('pins a note on an element and sends the place the page picked', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', undefined, previewTab);
    await openSharedFile(page);
    await pickCard(page);
    await page.getByTestId('note-editor-body').fill('Make this card wider.');
    await page.getByTestId('note-editor-save').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/notes');
    expect(sent.body).toMatchObject({ surface: 'shared_file', body: 'Make this card wider.', anchor: { artifactId: 'board01', version: 2, tag: 'h3', text: 'Meridian Clinics' } });
    await expect(page.locator('[data-testid="note-pin"][data-note-number="1"]')).toBeVisible();
    await expect(page.getByTestId('note-mode-toggle')).toHaveAttribute('aria-pressed', 'false');
});

test('keeps the pin on its element while the file scrolls', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', undefined, previewTab);
    await openSharedFile(page);
    await pickCard(page);
    await page.getByTestId('note-editor-body').fill('Make this card wider.');
    await page.getByTestId('note-editor-save').click();
    const pin = page.locator('[data-testid="note-pin"][data-note-number="1"]');
    await expect(pin).toBeVisible();
    const before = (await pin.boundingBox())!.y;

    await frameOf(page).locator('body').evaluate(() => window.scrollTo(0, 60));

    await expect.poll(async () => Math.round(before - (await pin.boundingBox())!.y)).toBe(60);
    expect(yak.sentTo('POST', '/threads/thread01/notes')).toHaveLength(1);
});

test('ignores a pick that the file sends while note mode is off, and a message that is malformed or too big', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', undefined, previewTab);
    await openSharedFile(page);
    const toParent = (message: string) => frameOf(page).locator('body').evaluate((_, text) => parent.postMessage(new Function(`return ${text}`)(), '*'), message);
    const pick = (anchor: string) => `{ type: 'yak.notes.pick', anchor: ${anchor}, rect: { x: 10, y: 10, width: 50, height: 20 } }`;

    await toParent(pick('{ id: null, selector: "body", tag: "body", text: "Forged" }'));
    await page.getByTestId('note-mode-toggle').click();
    await toParent(pick('{ id: null, selector: "x".repeat(2000), tag: "div", text: "t" }'));
    await toParent(`{ type: 'yak.notes.pick', anchor: { id: null, selector: "body", tag: "div", text: "t" }, rect: { x: NaN, y: 1, width: 1, height: 1 } }`);
    await toParent(`{ type: 'yak.notes.rects', items: Array.from({ length: 501 }, (_, index) => ({ key: "k" + index, rect: null })) }`);
    await toParent('"yak.notes.pick"');
    await toParent('{ type: "yak.notes.unknown" }');

    // A real pick after the forged ones still works, so the page was listening all along.
    await frameOf(page).locator(boardCard).click();
    await expect(page.getByTestId('note-editor')).toBeVisible();
    await expect(page.getByTestId('note-editor')).toContainText('Meridian Clinics');
});

test('turns note mode on with N and off with Escape, but not while typing or with a menu open', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', undefined, previewTab);
    await openSharedFile(page);
    const toggle = page.getByTestId('note-mode-toggle');

    await page.getByTestId('thread-composer-input').pressSequentially('n');
    await expect(toggle).toHaveAttribute('aria-pressed', 'false');

    await page.getByTestId('shared-file-bar').click({ position: { x: 2, y: 2 } });
    await page.keyboard.press('n');
    await expect(toggle).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByTestId('notes-hint')).toHaveText(/Click anything to pin a note. Esc cancels./);

    await page.keyboard.press('Escape');
    await expect(toggle).toHaveAttribute('aria-pressed', 'false');
    await expect(page.getByTestId('notes-hint')).toHaveAttribute('data-hint', 'idle');

    await page.getByTestId('preview-target-picker').click();
    await page.getByTestId('preview-target-menu').press('n');
    await expect(toggle).toHaveAttribute('aria-pressed', 'false');
});

test('turns note mode off with Escape typed inside the frame', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', undefined, previewTab);
    await openSharedFile(page);
    await page.getByTestId('note-mode-toggle').click();
    await expect(page.getByTestId('note-mode-toggle')).toHaveAttribute('aria-pressed', 'true');

    await frameOf(page).locator('body').press('Escape');

    await expect(page.getByTestId('note-mode-toggle')).toHaveAttribute('aria-pressed', 'false');
});

test('opens the file with its version pill, the idle hint and a sandboxed frame', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', undefined, previewTab);
    await openSharedFile(page);

    await expect(page.getByTestId('shared-file-version-pill')).toHaveText(/Version 2/);
    await expect(page.getByTestId('notes-hint')).toHaveText(/Turn on Add note or press N, then click anything to leave a note for Yak/);
    await expect(page.getByTestId('notes-hint')).toHaveAttribute('data-hint', 'idle');
    await expect(page.getByTestId('note-mode-toggle')).toHaveAttribute('title', 'Add note (N)');
    await expect(page.getByTestId('output-frame')).toHaveAttribute('sandbox', 'allow-scripts');
    await expect(page.getByTestId('output-frame')).toHaveAttribute('src', /notes=1/);
});

test('dismisses the idle hint for good, and keeps the note mode hint', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', undefined, previewTab);
    await openSharedFile(page);
    await page.getByTestId('notes-hint-dismiss').click();
    await expect(page.getByTestId('notes-hint')).toHaveCount(0);

    await yak.open('thread/files/shared-files', undefined, previewTab);
    await openSharedFile(page);
    await expect(page.getByTestId('note-mode-toggle')).toBeVisible();
    await expect(page.getByTestId('notes-hint')).toHaveCount(0);

    await page.getByTestId('note-mode-toggle').click();
    await expect(page.getByTestId('notes-hint')).toHaveAttribute('data-hint', 'mode');
});

/** Gives the shared file three versions: Jane asked for the first two and Priya for the last. */
const threeVersions = (props: { sharedFiles: SharedFile[] }): void => {
    const file = props.sharedFiles[0];
    file.versions = [{ ...file.versions[0], askedBy: file.firstAskedBy }, { ...file.versions[0], version: 3 }];
};

test('opens any version from the version menu and goes back to the latest', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', threeVersions, previewTab);
    await openSharedFile(page);
    const pill = page.getByTestId('shared-file-version-pill');
    const frame = page.getByTestId('output-frame');
    const askedBy = page.getByTestId('shared-file-bar').getByTestId('person-chip');
    await expect(pill).toHaveText('Version 3');
    await expect(askedBy).toHaveText(/Priya/);

    await pill.click();
    await page.getByTestId('shared-file-version-1').click();
    await expect(frame).toHaveAttribute('src', /version=1/);
    await expect(pill).toHaveText('Version 1 of 3');
    await expect(askedBy).toHaveText(/Jane/);
    await expect(page.getByTestId('note-mode-toggle')).toBeDisabled();

    await pill.click();
    await page.getByTestId('shared-file-version-3').click();
    await expect(frame).toHaveAttribute('src', /version=3/);
    await expect(pill).toHaveText('Version 3');
    await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();
});

test('keeps an earlier version open while a new version arrives', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', threeVersions, previewTab);
    await openSharedFile(page);
    await page.getByTestId('shared-file-version-pill').click();
    await page.getByTestId('shared-file-version-2').click();

    yak.props.sharedFiles[0].versions.push({ version: 4, anchorSequence: 6, createdAt: '2026-03-02T09:31:00+00:00', sizeBytes: 0, askedBy: [] });
    await page.clock.fastForward(10_000);

    await expect(page.getByTestId('shared-file-version-pill')).toHaveText('Version 2 of 4');
    await expect(page.getByTestId('output-frame')).toHaveAttribute('src', /version=2/);
});

test('goes back to the latest version when a note is picked from the list', async ({ yak, page }) => {
    await yak.open('thread/files/preview', undefined, previewTab);
    await openSharedFile(page);
    await page.getByTestId('shared-file-version-pill').click();
    await page.getByTestId('shared-file-version-1').click();
    await expect(page.getByTestId('note-pin')).toHaveCount(0);

    await showFromList(page, 1);

    await expect(page.locator('[data-testid="note-pin"][data-note-number="1"]')).toBeVisible();
    await expect(page.getByTestId('shared-file-version-pill')).not.toHaveText(/ of /);
});

test('disables the versions that Yak did not keep', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', (props) => void (props.sharedFiles[0].keptFromVersion = null), previewTab);
    await openSharedFile(page);
    await page.getByTestId('shared-file-version-pill').click();

    await expect(page.getByTestId('shared-file-version-1')).toHaveText('Version 1 · not kept');
    await expect(page.getByTestId('shared-file-version-1')).toHaveAttribute('aria-disabled', 'true');
    await expect(page.getByTestId('shared-file-version-2')).toHaveText(/Version 2 \(latest\)/);
});

test('shows no version menu for a file with one version', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', (props) => void (props.sharedFiles[0].versions = []), previewTab);
    await openSharedFile(page);
    await expect(page.getByTestId('shared-file-version-pill')).toHaveText('Shared file');
    await expect(page.getByTestId('shared-file-bar').getByRole('button', { name: /Version/ })).toHaveCount(0);
});

test('lists the running app and each shared HTML file in the picker, with the version', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', undefined, previewTab);
    await page.getByTestId('preview-target-picker').click();

    const menu = page.getByTestId('preview-target-menu');
    await expect(menu).toContainText('Running app');
    await expect(menu).toContainText('Shared files');
    await expect(page.getByTestId('preview-target-app')).toContainText('Branch preview');
    await expect(page.getByTestId('preview-target-file:board01')).toContainText('board.html');
    await expect(page.getByTestId('preview-target-file:board01')).toContainText('Version 2');
    await expect(menu).not.toContainText('latency.png');
});

test('lists no running app when the repository has no preview manifest', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', (props) => {
        props.thread.preview.targets[0].state = 'no_manifest';
        props.sharedFiles.push({ ...props.sharedFiles[0], id: 'second01', name: 'second.html' });
    }, previewTab);

    await page.getByTestId('preview-target-picker').click();

    await expect(page.getByTestId('preview-target-file:board01')).toBeVisible();
    await expect(page.getByTestId('preview-target-app')).toHaveCount(0);
});

test('shows the Preview tab as before in a thread without a shared HTML file', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', (props) => void (props.sharedFiles = []), previewTab);

    await expect(page.getByTestId('preview-toolbar')).toBeVisible();
    await expect(page.getByTestId('preview-target-picker')).toHaveCount(0);
    await expect(page.getByTestId('note-mode-toggle')).toHaveCount(0);
    await expect(page.getByTestId('shared-file-view')).toHaveCount(0);
    expect(yak.sentTo('GET', /\/raw$/)).toEqual([]);
});

test('opens a file from its card in the Preview tab, and keeps Open in a new tab', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files');
    const card = page.getByTestId('thread-shared-files').locator('[data-testid="shared-file-row"][data-file-name="board.html"]');
    const newTab = card.getByTestId('shared-file-open-tab').first();
    await expect(newTab).toHaveAttribute('href', /\/files\/board01$/);
    await expect(newTab).toHaveAttribute('target', '_blank');

    await card.getByTestId('shared-file-open').first().click();
    await expect(page.getByTestId('shared-file-view')).toBeVisible();
    await expect(page.getByTestId('preview-target-picker')).toContainText('board.html');
});

test('opens the file from the Overview rail in the Preview tab', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files');
    await page.locator('[data-testid="rail-shared-file"][data-file-name="board.html"]').getByTestId('shared-file-open').click();
    await expect(page.getByTestId('preview-panel')).toBeVisible();
    await expect(page.getByTestId('shared-file-view')).toBeVisible();
});

test('alone, the bar names nobody and pins carry no colour', async ({ yak, page }) => {
    await yak.open('thread/files/preview', (props) => {
        props.thread.sharedWorkStartedAt = null;
        props.sharedFiles.forEach((file) => ((file.askedBy = []), (file.firstAskedBy = [])));
    }, previewTab);
    await openSharedFile(page);

    const pin = page.getByTestId('note-pin').first();
    await expect(pin).toBeVisible();
    await expect(pin).not.toHaveAttribute('data-person-colour', /.+/);
    await expect(page.getByTestId('shared-file-bar').getByTestId('person-chip')).toHaveCount(0);
    await pin.click();
    await expect(page.getByTestId('note-pin-bubble')).not.toContainText('Jane');
});

test('with a teammate, the bar names who asked for the version and pins carry the author\'s colour', async ({ yak, page }) => {
    await yak.open('thread/files/preview', as(jane), previewTab);
    await openSharedFile(page);

    await expect(page.locator('[data-testid="note-pin"][data-note-number="1"][data-person-colour]')).toBeVisible();
    await expect(page.getByTestId('shared-file-bar').getByTestId('person-chip')).toHaveText(/asked by Priya/);
    await page.getByTestId('note-pin').first().click();
    await expect(page.getByTestId('note-pin-bubble')).toContainText('Jane');
});

test('keeps a draft open while a new version arrives, then shows the new version at the same scroll', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', undefined, previewTab);
    await openSharedFile(page);
    await pickCard(page);
    await page.getByTestId('note-editor-body').fill('Make it wider.');
    await frameOf(page).locator('body').evaluate(() => window.scrollTo(0, 600));
    await expect.poll(() => frameOf(page).locator('body').evaluate(() => window.scrollY)).toBe(600);

    // The next poll of the page's shared files brings version 3.
    yak.props.sharedFiles[0].versions.push({ version: 3, anchorSequence: 6, createdAt: '2026-03-02T09:31:00+00:00', sizeBytes: 0, askedBy: [] });
    await page.clock.fastForward(10_000);
    await expect(page.getByTestId('shared-file-version-pill')).toHaveText(/Version 3/);

    await expect(page.getByTestId('note-editor')).toBeVisible();
    await expect(page.getByTestId('note-editor-body')).toHaveValue('Make it wider.');
    await expect(page.getByTestId('output-frame')).toHaveAttribute('src', /version=2/);

    // The editor follows its element, which the scroll moved above the window, so save from the field.
    await page.getByTestId('note-editor-body').press('ControlOrMeta+Enter');

    await expect(page.getByTestId('output-frame')).toHaveAttribute('src', /version=3/);
    expect((await yak.waitForSent('POST', '/threads/thread01/notes')).body.anchor.version).toBe(2);
    await expect.poll(() => frameOf(page).locator('body').evaluate(() => window.scrollY)).toBe(600);
});

test('marks a done note with a check, a brief tint and a quiet dot that says from note 1', async ({ yak, page }) => {
    await yak.open('thread/files/preview', (props) => void (props.thread.sharedWorkStartedAt = null), previewTab);
    yak.answers['/threads/thread01/notes'].notes.forEach((note: { author: unknown }) => (note.author = null));
    await openSharedFile(page);
    const pin = page.getByTestId('note-pin').first();
    await expect(pin).toHaveAttribute('data-note-state', 'ready');
    await page.evaluate(() => {
        (window as unknown as { tints: number }).tints = 0;
        new MutationObserver((records) => records.forEach((record) => record.addedNodes.forEach((node) => node instanceof Element && node.matches('[data-testid="note-just-done"]') && (window as unknown as { tints: number }).tints++))).observe(document.body, { childList: true, subtree: true });
    });

    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    const notes = yak.answers['/threads/thread01/notes'].notes;
    Object.assign(notes[0], { state: 'sent', sendKey: 'send01', sentAt: '2026-03-02T09:31:00+00:00' });
    yak.append('notes.changed', {});
    await expect(pin).toHaveAttribute('data-note-state', 'sent');

    Object.assign(notes[0], { state: 'done', answeredAt: '2026-03-02T09:32:00+00:00', outcome: 'done', outcomeSummary: 'Widened it.' });
    yak.append('notes.changed', {});

    await expect(pin).toHaveAttribute('data-note-state', 'done');
    await expect(page.getByTestId('note-mark').first()).toHaveAttribute('title', 'from note 1');
    expect(await page.evaluate(() => (window as unknown as { tints: number }).tints)).toBeGreaterThan(0);
});

test('shows a Markdown file formatted, switches to its source, and turns note mode off there', async ({ yak, page }) => {
    yak.answer('GET', '/files/*/raw', ({ query }) => (query.source === '1' ? { body: '# Rollout plan\n\n- Ship the gateway', contentType: 'text/plain' } : { body: boardHtml(), contentType: 'text/html' }));
    await yak.open('thread/files/shared-files', (props) => void (props.sharedFiles[0].name = 'plan.md'), previewTab);
    await openSharedFile(page, 'plan.md');
    const toggle = page.getByTestId('note-mode-toggle');

    await expect(page.getByTestId('shared-file-formatted')).toHaveAttribute('aria-pressed', 'true');
    await expect(frameOf(page).locator(boardCard)).toBeVisible();
    await toggle.click();
    await page.getByTestId('shared-file-source').click();

    await expect(page.getByTestId('shared-file-source-view')).toContainText('# Rollout plan');
    await expect(page.getByTestId('output-frame')).toHaveCount(0);
    await expect(toggle).toHaveAttribute('aria-pressed', 'false');
    await expect(toggle).toBeDisabled();

    await page.getByTestId('shared-file-formatted').click();
    await expect(frameOf(page).locator(boardCard)).toBeVisible();
    await expect(toggle).toBeEnabled();
});

test('shows no Formatted and Source switch for an HTML file', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', undefined, previewTab);
    await openSharedFile(page);

    await expect(page.getByTestId('shared-file-formatted')).toHaveCount(0);
});
