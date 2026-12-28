import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';

/* The newest page of an idea stands beside its conversation. The server is `ideas/thread-with-page`: a sketch, a newer page with two versions, the summary and the request. */
const withPage = 'ideas/thread-with-page';
const sketch = 'FIRSTSKETCHHTML00000000000';
const invoices = 'DARKINVOICESHTML0000000000';
const root = join(import.meta.dirname, '../../..');
const notesScript = readFileSync(join(root, 'public/yak-notes.js'), 'utf8');
/** A page that puts the cursor in its own field when it loads. */
const html = (title: string) => `<!doctype html><html><head><script>${notesScript}</script><title>${title}</title></head><body><h1>${title}</h1><input aria-label="Seats"><script>document.querySelector('input').focus()</script></body></html>`;

const shown = (page: Page) => page.getByTestId('shared-file-view');
const composer = (page: Page) => page.getByTestId('thread-composer-input');
const item = (page: Page, name: string) => page.locator(`[data-testid="idea-row-item"][data-file-name="${name}"]`);
const pick = (page: Page, name: string) => item(page, name).getByRole('button').click();
const inPage = (page: Page) => page.frameLocator('[data-testid="output-frame"]');

async function openIdea(yak: Yak, at = '', name: 'ideas/thread' | 'ideas/thread-with-page' = withPage): Promise<void> {
    yak.answer('GET', '/files/*/raw', ({ path }) => ({ body: html(path.split('/')[2]), contentType: 'text/html' }));
    await yak.open(name, undefined, `/threads/${name === withPage ? 'dream011' : 'dream010'}${at}`);
    await expect(composer(yak.page)).toBeVisible();
}

/** The agent saves pages, and the thread page asks for the files again. */
async function save(yak: Yak, ...ids: string[]): Promise<void> {
    const createdAt = '2026-03-02T09:31:00+00:00';
    const base = { kind: 'report', sizeBytes: 10, sharedWithTeam: false, anchorSequence: null, updatedAt: null, keptFromVersion: 1, versions: [], askedBy: [], firstAskedBy: [], page: { title: null, parts: null, isGone: false } };
    yak.props.sharedFiles = [...yak.props.sharedFiles, ...ids.map((id) => ({ ...base, id, name: `${id}.html`, url: `/files/${id}`, createdAt }))];
    const answered = yak.page.waitForResponse((response) => response.request().headers()['x-inertia-partial-data']?.includes('sharedFiles') === true);
    await yak.page.clock.runFor(10_500);
    await answered;
}

test.describe('with room beside the conversation', () => {
    test.use({ viewport: { width: 1300, height: 800 } });

    test('opens with the newest page, and not with the summary', async ({ yak, page }) => {
        await openIdea(yak);

        await expect(shown(page)).toHaveAttribute('data-file-id', invoices);
        await expect(page.getByTestId('idea-page-name')).toHaveText(/One invoice, two themes/);
        await expect(page.getByTestId('thread-sidebar')).toHaveCount(0);
        await expect(page.getByTestId('thread-dock-toggles')).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Overview' })).toHaveCount(0);
        await expect(composer(page)).toBeInViewport();
    });

    test('says that there is no picture yet, and shows the first one when it is saved', async ({ yak, page }) => {
        await openIdea(yak, '', 'ideas/thread');
        await expect(page.getByTestId('idea-no-picture')).toBeVisible();
        await expect(page.getByTestId('everything-so-far')).toHaveCount(0);

        await save(yak, 'FIRST');
        await expect(shown(page)).toHaveAttribute('data-file-id', 'FIRST');
    });

    test('shows the last of several new pages, and leaves the cursor in the message box', async ({ yak, page }) => {
        await openIdea(yak);
        await expect(inPage(page).getByRole('heading')).toHaveText(invoices);
        await composer(page).fill('Make it');
        // The mouse rests over the page while the person types.
        await shown(page).hover();

        await save(yak, 'NEWA', 'NEWB');
        await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWB');
        await expect(inPage(page).getByRole('heading')).toHaveText('NEWB');
        await expect(composer(page)).toBeFocused();
        await page.keyboard.type(' blue');
        await expect(composer(page)).toHaveValue('Make it blue');
    });

    test('steps aside for a question with pictures that arrives, unless the person opens it again', async ({ yak, page }) => {
        const { question, card } = savedPage('thread/questions/attachments').props;
        await openIdea(yak, '#panel=preview');
        await expect(shown(page)).toBeVisible();
        const { composer: before, card: noCard } = structuredClone(yak.props);

        Object.assign(yak.props, { question, card, composer: { ...before, state: 'working' } });
        yak.append('question', { open: true });
        await expect(page.getByTestId('questions-form')).toBeVisible();
        await expect(shown(page)).toHaveCount(0);

        await page.locator('[data-testid="idea-page-line"][data-file-name="dark-invoices.html"]').last().getByRole('button').click();
        await expect(shown(page)).toHaveAttribute('data-file-id', invoices);

        Object.assign(yak.props, { question: null, card: noCard, composer: before });
        yak.append('question', { open: false });
        await expect(page.getByTestId('questions-form')).toHaveCount(0);
        await expect(shown(page)).toHaveAttribute('data-file-id', invoices);
    });

    test('a question with pictures waits for the end of a note, and does not close the picture for a later one', async ({ yak, page }) => {
        const { question, card } = savedPage('thread/questions/attachments').props;
        const write = async (): Promise<void> => {
            await expect(inPage(page).getByRole('heading')).toHaveText(invoices);
            await shown(page).hover();
            await page.keyboard.press('n');
            await inPage(page).getByRole('heading').click();
            await page.getByTestId('note-editor-body').fill('Bigger');
        };
        const cancel = () => page.getByTestId('note-editor').getByRole('button', { name: 'Cancel' }).click();
        await openIdea(yak);
        await write();

        Object.assign(yak.props, { question, card, composer: { ...yak.props.composer, state: 'working' } });
        yak.append('question', { open: true });
        await expect(page.getByTestId('questions-form')).toBeVisible();
        await expect(page.getByTestId('note-editor-body')).toHaveValue('Bigger');
        await cancel();
        await expect(shown(page)).toHaveCount(0);

        await page.locator('[data-testid="idea-page-line"][data-file-name="dark-invoices.html"]').last().getByRole('button').click();
        await write();
        await cancel();
        await expect(page.getByTestId('note-editor')).toHaveCount(0);
        // Pointing is still on. A second note needs a picture that stayed: one that closes is still there for a moment.
        await inPage(page).getByRole('heading').click();
        await page.getByTestId('note-editor-body').fill('Bigger');
        await expect(page.getByTestId('note-editor-body')).toHaveValue('Bigger');
    });

    test('a page that did not load well says so, and Try again loads it once more', async ({ yak, page }) => {
        let isBroken = true;
        yak.answer('GET', '/files/*/raw', ({ path }) => ({ body: isBroken ? '<h1>Bad gateway</h1>' : html(path.split('/')[2]), contentType: 'text/html' }));
        await yak.open(withPage);
        const doubt = page.getByTestId('page-load-doubt');
        await expect(inPage(page).getByRole('heading')).toHaveText('Bad gateway');
        await expect(doubt).toHaveCount(0);

        await page.clock.runFor(2_500);
        await expect(doubt).toContainText('This page did not load well.');

        isBroken = false;
        await doubt.getByRole('button', { name: 'Try again' }).click();
        await expect(inPage(page).getByRole('heading')).toHaveText(invoices);
        await page.clock.runFor(2_500);
        await expect(doubt).toHaveCount(0);
    });

    test('a new page does not take over from another file, and picking the newest hands it back', async ({ yak, page }) => {
        await openIdea(yak);
        await pick(page, 'first-sketch.html');
        await expect(shown(page)).toHaveAttribute('data-file-id', sketch);

        await save(yak, 'NEWA');
        await expect(item(page, 'NEWA.html')).toBeVisible();
        await expect(shown(page)).toHaveAttribute('data-file-id', sketch);

        await pick(page, 'NEWA.html');
        await save(yak, 'NEWB');
        await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWB');
    });

    test('a new page shows itself again once the person is back at the latest version', async ({ yak, page }) => {
        await openIdea(yak);
        const versions = page.getByTestId('shared-file-version-pill');
        await versions.click();
        await page.getByTestId('shared-file-version-1').click();
        await save(yak, 'NEWA');
        await expect(item(page, 'NEWA.html')).toBeVisible();
        await expect(shown(page)).toHaveAttribute('data-file-id', invoices);

        await pick(page, 'NEWA.html');
        await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWA');
        await pick(page, 'dark-invoices.html');
        await expect(shown(page)).toHaveAttribute('data-file-id', invoices);
    });

    test('going to an earlier version and back leaves the next page free to show itself', async ({ yak, page }) => {
        await openIdea(yak);
        await page.getByTestId('shared-file-version-pill').click();
        await page.getByTestId('shared-file-version-1').click();
        await page.getByTestId('shared-file-version-pill').click();
        await page.getByTestId('shared-file-version-2').click();
        await save(yak, 'NEWA');
        await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWA');
    });

    test('waits while the person types in the page', async ({ yak, page }) => {
        await openIdea(yak);
        await inPage(page).getByLabel('Seats').click();
        await page.keyboard.type('12');
        await save(yak, 'NEWA');
        await expect(page.locator('[data-testid="idea-page-line"][data-file-name="NEWA.html"]')).toBeVisible();
        await expect(inPage(page).getByLabel('Seats')).toHaveValue('12');

        await composer(page).click();
        await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWA');
    });

    test('waits while the person writes a note on the page', async ({ yak, page }) => {
        await openIdea(yak);
        await expect(inPage(page).getByRole('heading')).toHaveText(invoices);
        await shown(page).hover();
        await page.keyboard.press('n');
        await inPage(page).getByRole('heading').click();
        await page.getByTestId('note-editor-body').fill('Bigger');
        await save(yak, 'NEWA');
        await expect(page.locator('[data-testid="idea-page-line"][data-file-name="NEWA.html"]')).toBeVisible();
        await expect(page.getByTestId('note-editor-body')).toHaveValue('Bigger');
        await expect(shown(page)).toHaveAttribute('data-file-id', invoices);

        await page.getByTestId('note-editor').getByRole('button', { name: 'Cancel' }).click();
        await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWA');
    });

    test('a thread that is no idea opens nothing by itself', async ({ yak, page }) => {
        yak.answer('GET', '/files/*/raw', { body: html('x'), contentType: 'text/html' });
        await yak.open(withPage, (props) => {
            delete props.idea;
        });
        await expect(composer(page)).toBeVisible();
        await save(yak, 'NEWA');

        await expect(page.locator('[data-testid="shared-file-row"][data-file-name="NEWA.html"]')).toBeVisible();
        await expect(page.getByTestId('thread-dock')).toHaveCount(0);
        await expect(page.getByTestId('thread-sidebar')).toHaveAttribute('data-open', 'true');
        await expect(page.getByTestId('thread-dock-toggle-preview')).toBeVisible();
        for (const part of ['idea-back', 'idea-badge', 'idea-rest', 'idea-ticket', 'idea-build', 'idea-page-line', 'everything-so-far', 'idea-suggestions']) {
            await expect(page.getByTestId(part)).toHaveCount(0);
        }
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('stays in Talk, marks the new page on the Picture tab and shows it on a tap', async ({ yak, page }) => {
        await openIdea(yak);
        await expect(page.getByTestId('thread-phone-tabs').getByRole('tab')).toHaveText(['Talk', 'Picture']);
        await expect(page.getByTestId('thread-phone-tab-chat')).toHaveAttribute('aria-selected', 'true');
        await expect(page.getByTestId('thread-phone-tab-preview-dot')).toBeVisible();

        await page.getByTestId('thread-phone-tab-preview').click();
        await expect(shown(page)).toHaveAttribute('data-file-id', invoices);
        await expect(page.getByTestId('thread-phone-tab-preview-dot')).toHaveCount(0);

        await page.getByTestId('thread-phone-tab-chat').click();
        await save(yak, 'NEWA');
        await expect(page.getByTestId('thread-phone-tab-preview-dot')).toBeVisible();
        await expect(page.getByTestId('thread-phone-tab-chat')).toHaveAttribute('aria-selected', 'true');
        await page.getByTestId('thread-phone-tab-preview').click();
        await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWA');
    });

    test('a tap on the marked Picture tab shows the new page after an older file, from Talk and from Picture', async ({ yak, page }) => {
        const pickSketch = async () => {
            await pick(page, 'first-sketch.html');
            await expect(shown(page)).toHaveAttribute('data-file-id', sketch);
        };
        await openIdea(yak);
        await page.getByTestId('thread-phone-tab-preview').click();
        await pickSketch();

        await page.getByTestId('thread-phone-tab-chat').click();
        await save(yak, 'NEWA');
        await page.getByTestId('thread-phone-tab-preview').click();
        await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWA');
        await expect(page.getByTestId('thread-phone-tab-preview-dot')).toHaveCount(0);

        await pickSketch();
        await save(yak, 'NEWB');
        await expect(page.getByTestId('thread-phone-tab-preview-dot')).toBeVisible();
        await expect(shown(page)).toHaveAttribute('data-file-id', sketch);
        await page.getByTestId('thread-phone-tab-preview').click();
        await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWB');
        await expect(page.getByTestId('thread-phone-tab-preview-dot')).toHaveCount(0);
    });
});
