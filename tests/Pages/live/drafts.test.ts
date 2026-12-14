import { expect, priya, test } from '../support/yak.ts';
import { answerNoteSaved, draft, expectNoLiveLayer, flushLive, openChanges, openFile, openSource, openTeam, pickTarget, serveSource, startDraft, startLinesDraft, startSourceDraft, twoPeople } from './helpers.ts';

test('shows a teammate\'s note draft on the output as it is typed, and takes it away when the note is saved', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    answerNoteSaved(other);
    await openFile(yak);
    await openFile(other);

    await expect(async () => {
        await startDraft(other.page, 'Make the amount bold');
        await expect(draft(page)).toBeVisible({ timeout: 1000 });
    }).toPass();

    await expect(draft(page)).toContainText('Priya');
    await expect(draft(page)).toContainText('writing');
    await expect(draft(page)).toContainText('Make the amount bold');
    await expect(draft(page)).toHaveAttribute('data-person-id', String(priya.id));

    await other.page.getByTestId('note-editor-save').click();

    await expect(other.page.getByTestId('note-pin')).toHaveCount(2);
    await expect(draft(page)).toHaveCount(0);
});

test('shows a teammate\'s note draft on the output and nowhere else', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(yak);
    await openFile(other);

    await startDraft(other.page, 'Secret wording for the card');

    await expect(draft(page)).toContainText('Secret wording for the card');
    await expect(page.getByText('Secret wording for the card')).toHaveCount(1);
    await expect(page.getByTestId('thread-composer-input')).toHaveValue('');
    await expect(page.getByTestId('thread-typing')).toHaveCount(0);
});

test('removes the draft when its author cancels or closes the page', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(yak);
    await openFile(other);

    await startDraft(other.page, 'First thought');
    await expect(draft(page)).toContainText('First thought');
    await other.page.getByTestId('note-editor-cancel').click();
    await expect(draft(page)).toHaveCount(0);

    await startDraft(other.page, 'Second thought');
    await expect(draft(page)).toContainText('Second thought');
    await other.page.goto('about:blank');

    await expect(draft(page)).toHaveCount(0);
});

test('shows markup typed into a draft as text', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(yak);
    await openFile(other);

    await startDraft(other.page, '<b>x</b>');

    await expect(draft(page)).toContainText('<b>x</b>');
    await expect(draft(page).locator('b')).toHaveCount(0);
});

test('shows no draft from a teammate who left the file with a draft open and came back', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(yak);
    await openFile(other);
    await startDraft(other.page, 'Ghost draft text');
    await expect(draft(page)).toContainText('Ghost draft text');

    await pickTarget(other.page, 'app');
    await expect(draft(page)).toHaveCount(0);
    await pickTarget(other.page, `file:${yak.props.sharedFiles[0].id}`);

    await expect(other.page.getByTestId('shared-file-view')).toBeVisible();
    await expect(other.page.getByTestId('note-editor-body')).toHaveCount(0);
    // Priya is on the file again, and the follow face says so; the draft she left behind stays gone.
    await expect(page.locator(`[data-testid="thread-presence"] [data-person-id="${priya.id}"]`)).toHaveAttribute('data-followable', 'true');
    await expect(draft(page)).toHaveCount(0);
    await expect(page.getByText('Ghost draft text')).toHaveCount(0);
});

test('counts a teammate\'s note that is still being written in the tray', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openFile(yak);
    await openFile(other);
    await expect(page.getByTestId('notes-tray')).toContainText('for Yak');
    await expect(page.getByTestId('notes-tray-writing')).toHaveCount(0);

    await startDraft(other.page, 'Make the amount bold');

    await expect(page.getByTestId('notes-tray-writing')).toBeVisible();
    await expect(page.getByTestId('notes-tray')).toContainText('1 ready, 1 still being written');
    await other.page.getByTestId('note-editor-cancel').click();
    await expect(page.getByTestId('notes-tray-writing')).toHaveCount(0);
    await expect(page.getByTestId('notes-tray')).toContainText('for Yak');
});

test('shows a teammate\'s note draft on a diff line while it is typed', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openChanges(yak.page);
    await openChanges(other.page);

    await startLinesDraft(other.page, 'Use the shared date helper');

    await expect(draft(page)).toContainText('Priya');
    await expect(draft(page)).toContainText('writing');
    await expect(draft(page)).toContainText('Use the shared date helper');
    await expect(page.getByTestId('note-editor')).toHaveCount(0);
    await expect(page.getByTestId('thread-conversation')).not.toContainText('shared date helper');

    await other.page.getByTestId('note-editor-cancel').click();

    await expect(draft(page)).toHaveCount(0);
});

test('shows no draft from a teammate who has another file open', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    await openChanges(yak.page);
    await openChanges(other.page);
    await page.getByTestId('changes-file-resources/js/board/Other.tsx').locator('button').first().click();
    await expect(page.getByTestId('changes-file-resources/js/board/Other.tsx')).toContainText('Other.tsx');

    await startLinesDraft(other.page, 'Not for Jane to see');
    await expect(other.page.getByTestId('note-editor-body')).toHaveValue('Not for Jane to see');
    await flushLive(other.page);

    await expect(draft(page)).toHaveCount(0);
});

test('shows a teammate\'s note draft in the source editor while it is typed', async ({ yak, join, page }) => {
    const other = await twoPeople(yak, join);
    serveSource(yak);
    serveSource(other);
    await openSource(yak.page);
    await openSource(other.page);

    await expect(async () => {
        await startSourceDraft(other.page, 'Make these a list');
        await expect(draft(page)).toBeVisible({ timeout: 1000 });
    }).toPass();

    await expect(draft(page)).toContainText('Priya');
    await expect(draft(page)).toContainText('Make these a list');
    await expect(page.getByTestId('thread-conversation')).not.toContainText('Make these a list');

    await other.page.getByTestId('note-editor-cancel').click();

    await expect(draft(page)).toHaveCount(0);
});

test('sends nothing for a code draft typed by a person alone', async ({ yak, page }) => {
    await openTeam(yak);
    serveSource(yak);
    await openSource(page);

    await startSourceDraft(page, 'A code note typed alone');
    await expect(page.getByTestId('note-editor-body')).toHaveValue('A code note typed alone');
    await flushLive(page);

    expect(yak.live.whispers).toEqual([]);
    await expectNoLiveLayer(page);
});
