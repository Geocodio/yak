import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';

/* The newest page of an idea stands beside its conversation. The server is `ideas/thread-with-page`: a sketch, a newer page and the summary. */
const withPage = 'ideas/thread-with-page';
const sketch = 'FIRSTSKETCHHTML00000000000';
const invoices = 'DARKINVOICESHTML0000000000';
const root = join(import.meta.dirname, '../../..');
const notesScript = readFileSync(join(root, 'public/yak-notes.js'), 'utf8');
/** A page that puts the cursor in its own field when it loads. */
const html = (title: string) => `<!doctype html><html><head><script>${notesScript}</script><title>${title}</title></head><body><h1>${title}</h1><input aria-label="Seats"><script>document.querySelector('input').focus()</script></body></html>`;

const shown = (page: Page) => page.getByTestId('shared-file-view');
const composer = (page: Page) => page.getByTestId('thread-composer-input');
const inPage = (page: Page) => page.frameLocator('[data-testid="output-frame"]');

async function openIdea(yak: Yak, at = '', name: 'ideas/thread' | 'ideas/thread-with-page' = withPage): Promise<void> {
    yak.answer('GET', '/files/*/raw', ({ path }) => ({ body: html(path.split('/')[2]), contentType: 'text/html' }));
    await yak.open(name, undefined, `/threads/${name === withPage ? 'dream011' : 'dream010'}${at}`);
    await expect(composer(yak.page)).toBeVisible();
}

/** The agent saves pages, and the thread page asks for the files again. */
async function save(yak: Yak, ...ids: string[]): Promise<void> {
    const createdAt = '2026-03-02T09:31:00+00:00';
    const base = { kind: 'report', sizeBytes: 10, sharedWithTeam: false, anchorSequence: null, updatedAt: null, keptFromVersion: 1, versions: [], askedBy: [], firstAskedBy: [] };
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
        await expect(page.getByTestId('thread-sidebar')).toHaveAttribute('data-open', 'false');
        await expect(composer(page)).toBeInViewport();
    });

    test('looks as before while there is no page, and shows the first one when it is saved', async ({ yak, page }) => {
        await openIdea(yak, '', 'ideas/thread');
        await expect(page.getByTestId('thread-dock')).toHaveCount(0);
        await expect(page.getByTestId('thread-sidebar')).toHaveAttribute('data-open', 'true');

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

    test('a new page does not take over from another file, and picking the newest hands it back', async ({ yak, page }) => {
        await openIdea(yak);
        await page.getByTestId('preview-target-picker').click();
        await page.getByTestId(`preview-target-file:${sketch}`).click();
        await expect(shown(page)).toHaveAttribute('data-file-id', sketch);

        await save(yak, 'NEWA');
        await expect(page.locator('[data-testid="shared-file-row"][data-file-name="NEWA.html"]')).toBeVisible();
        await expect(shown(page)).toHaveAttribute('data-file-id', sketch);

        await page.getByTestId('preview-target-picker').click();
        await page.getByTestId('preview-target-file:NEWA').click();
        await save(yak, 'NEWB');
        await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWB');
    });

    for (const [name, leave] of [['closing it', 'preview'], ['another panel', 'files']]) {
        test(`Preview shows the newest page again after an older file and ${name}`, async ({ yak, page }) => {
            await openIdea(yak);
            await page.getByTestId('preview-target-picker').click();
            await page.getByTestId(`preview-target-file:${sketch}`).click();
            await expect(shown(page)).toHaveAttribute('data-file-id', sketch);

            await page.getByTestId(`thread-dock-toggle-${leave}`).click();
            await expect(shown(page)).toHaveCount(0);
            await page.getByTestId('thread-dock-toggle-preview').click();
            await expect(shown(page)).toHaveAttribute('data-file-id', invoices);

            await save(yak, 'NEWA');
            await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWA');
        });
    }

    test('a new page does not open a closed Preview or leave another panel, and Preview then shows it', async ({ yak, page }) => {
        await openIdea(yak);
        await page.getByTestId('thread-dock-toggle-files').click();
        await save(yak, 'NEWA');
        await expect(page.getByTestId('thread-dock-toggle-files')).toHaveAttribute('aria-pressed', 'true');

        await page.getByTestId('thread-dock-toggle-files').click();
        await save(yak, 'NEWB');
        await expect(page.locator('[data-testid="shared-file-row"][data-file-name="NEWB.html"]')).toBeVisible();
        await expect(page.getByTestId('thread-dock-toggle-preview')).toHaveAttribute('aria-pressed', 'false');

        await page.getByTestId('thread-dock-toggle-preview').click();
        await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWB');
    });

    test('waits while the person types in the page', async ({ yak, page }) => {
        await openIdea(yak);
        await inPage(page).getByLabel('Seats').click();
        await page.keyboard.type('12');
        await save(yak, 'NEWA');
        await expect(page.locator('[data-testid="shared-file-row"][data-file-name="NEWA.html"]')).toBeVisible();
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
        await expect(page.locator('[data-testid="shared-file-row"][data-file-name="NEWA.html"]')).toBeVisible();
        await expect(page.getByTestId('note-editor-body')).toHaveValue('Bigger');
        await expect(shown(page)).toHaveAttribute('data-file-id', invoices);

        await page.getByTestId('note-editor').getByRole('button', { name: 'Cancel' }).click();
        await expect(shown(page)).toHaveAttribute('data-file-id', 'NEWA');
    });

    test('an address that names a panel or a message keeps winning', async ({ yak, page }) => {
        await openIdea(yak, '#panel=files');
        await expect(page.getByTestId('thread-dock-toggle-files')).toHaveAttribute('aria-pressed', 'true');

        await page.goto('about:blank');
        await openIdea(yak, '#turn-1');
        await expect(page.getByTestId('thread-sidebar')).toHaveAttribute('data-open', 'true');
        await expect(page.getByTestId('thread-dock')).toHaveCount(0);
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
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('stays in Chat, marks the new page on the Preview tab and shows it on a tap', async ({ yak, page }) => {
        await openIdea(yak);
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

    test('a tap on the marked Preview tab shows the new page after an older file, from Chat and from Preview', async ({ yak, page }) => {
        const pickSketch = async () => {
            await page.getByTestId('preview-target-picker').click();
            await page.getByTestId(`preview-target-file:${sketch}`).click();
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
