import { expect, savedPage, test } from '../support/yak.ts';
import { answerNoteStore, appHtml, appOrigin, frameOf, previewTab, serveFrames } from './helpers.ts';

const unavailable = '[data-testid="app-notes-unavailable"]';

test.beforeEach(({ yak }) => {
    serveFrames(yak);
    answerNoteStore(yak);
});

test('pins a note on the running app and sends its page and element', async ({ yak, page }) => {
    await yak.open('thread/files/shared-files', (props) => {
        props.thread.preview.targets[0].state = 'ready';
        props.thread.preview.targets[0].url = `${appOrigin}/`;
        props.thread.preview.state = 'ready';
    }, previewTab);
    await expect(page.getByTestId('output-stage')).toBeVisible();
    await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();

    await page.getByTestId('note-mode-toggle').click();
    await frameOf(page).locator('#marta').click();
    await expect(page.getByTestId('note-editor')).toContainText('New note · “Call with Marta Visser”');
    await page.getByTestId('note-editor-body').fill('Add the call date here.');
    await page.getByTestId('note-editor-save').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/notes');
    expect(sent.body).toMatchObject({ surface: 'app', body: 'Add the call date here.', anchor: { path: '/', tag: 'li', text: 'Call with Marta Visser' } });
    expect(sent.body.anchor.frameWidth).toBeGreaterThan(300);
    expect(sent.body.anchor.rect.width).toBeGreaterThan(0);
    await expect(page.locator('[data-testid="note-pin"][data-note-number="1"]')).toBeVisible();
});

test.describe('with the app ready and two notes', () => {
    test.beforeEach(async ({ yak, page }) => {
        await yak.open('thread/files/preview', (props) => {
            for (const app of [...props.thread.preview.apps, ...props.thread.preview.targets.flatMap((target) => target.apps)]) {
                app.hasApi = true;
            }
        }, previewTab);
        await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();
    });

    test('shows pins only on their page', async ({ page }) => {
        await expect(page.getByTestId('note-pin')).toHaveCount(1);

        await frameOf(page).locator('#open-northwind').click();
        await expect(page.getByTestId('note-pin')).toHaveCount(0);

        await frameOf(page).locator('#go-back').click();
        await expect(page.getByTestId('note-pin')).toHaveCount(1);
    });

    test('lists a note left on another page of the app, and Show takes the preview back to it', async ({ page }) => {
        await frameOf(page).locator('#open-northwind').click();
        await expect(page.getByTestId('note-pin')).toHaveCount(0);
        await expect(page.getByTestId('notes-tray')).toContainText('1 on board.html, 1 on page /');

        await page.getByTestId('notes-tray-toggle').click();
        const row = page.getByTestId('notes-list').locator('[data-testid="notes-list-row"][data-note-number="2"]');
        await expect(row).toContainText('Add the call date here.');
        await expect(row).toContainText('“Call with Marta Visser”');
        await row.getByTestId('notes-list-show').click();

        await expect(page.getByTestId('notes-list')).toHaveCount(0);
        await expect(page.getByTestId('note-pin-bubble')).toContainText('Add the call date here.');
        await expect(page.getByTestId('notes-tray')).toContainText('1 on this page');
    });

    test('a click inside the running app closes the list', async ({ page }) => {
        await page.getByTestId('notes-tray-toggle').click();
        await expect(page.getByTestId('notes-list')).toBeVisible();

        await frameOf(page).locator('body').click({ position: { x: 5, y: 5 } });

        await expect(page.getByTestId('notes-list')).toHaveCount(0);
    });

    test('Show from the list leaves the Requests view for the page of the note', async ({ page }) => {
        await page.getByTestId('preview-view-requests').click();
        await expect(page.getByTestId('app-preview-view')).toHaveCount(0);

        await page.getByTestId('notes-tray-toggle').click();
        await page.getByTestId('notes-list').locator('[data-testid="notes-list-row"][data-note-number="2"]').getByTestId('notes-list-show').click();

        await expect(page.getByTestId('preview-view-page')).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByTestId('note-pin-bubble')).toContainText('Add the call date here.');
    });

    test('counts the open notes of the running app in the picker, apart from the file\'s', async ({ page }) => {
        await page.getByTestId('preview-target-picker').click();

        await expect(page.getByTestId('preview-target-app').getByTestId('preview-target-notes')).toHaveText('1');
        await expect(page.getByTestId('preview-target-file:board01').getByTestId('preview-target-notes')).toHaveText('1');
    });

    test('ignores a pick from a nested frame and from a page on another origin inside the frame', async ({ yak, page }) => {
        const forged = '{ type: "yak.notes.pick", anchor: { id: null, selector: "body", tag: "body", text: "forged" }, rect: { x: 0, y: 0, width: 10, height: 10 } }';
        yak.answer('GET', 'https://other.example.test/', { body: `<!doctype html><script>window.parent.postMessage(${forged}, "*");</script>`, contentType: 'text/html' });
        await page.getByTestId('note-mode-toggle').click();

        await frameOf(page).locator('body').evaluate((_, message) => {
            const nested = document.createElement('iframe');
            nested.srcdoc = `<script>top.postMessage(${message}, "*")<\/script>`;
            document.body.appendChild(nested);
        }, forged);
        await frameOf(page).locator('iframe').waitFor({ state: 'attached' });
        await frameOf(page).locator('body').evaluate(() => void (location.href = 'https://other.example.test/'));
        await yak.waitForSent('GET', 'https://other.example.test/');

        await expect(page.getByTestId('note-editor')).toHaveCount(0);
        // The app comes back and a real pick still opens the editor, so the page listened all along.
        await page.getByTestId('preview-reload').click();
        await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();
        await page.getByTestId('note-mode-toggle').click();
        await frameOf(page).locator('#marta').click();
        await expect(page.getByTestId('note-editor')).toBeVisible();
    });

});

test('shows the picture link of a note that has its picture, and none before', async ({ yak, page }) => {
    const notes = savedPage('thread/files/preview').answers!['/threads/thread01/notes'];
    yak.answer('GET', '/threads/thread01/notes', { json: notes });
    await yak.open('thread/files/preview', undefined, previewTab);
    await expect(page.getByTestId('note-mode-toggle')).toBeEnabled();
    await page.getByTestId('note-pin').click();
    await expect(page.getByTestId('note-pin-bubble')).toBeVisible();
    await expect(page.getByTestId('note-pin-screenshot')).toHaveCount(0);
    await page.getByTestId('note-pin').click();

    notes.notes[1].anchor.screenshotUrl = 'https://yak.test/task-attachments/7?expires=1&signature=abc';
    await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
    yak.append('notes.changed', {});
    await page.getByTestId('note-pin').click();

    await expect(page.getByTestId('note-pin-screenshot')).toContainText('Screenshot');
    await expect(page.getByTestId('note-pin-screenshot')).toHaveAttribute('href', /task-attachments\/7\?expires=1&signature=/);
});

test.describe('an app that never starts the notes script', () => {
    const unready = (props: { appNotes?: { policyRewrite: boolean; repositorySlug: string | null } }, policyRewrite = false) => {
        props.appNotes!.repositorySlug = 'acme/widgets';
        props.appNotes!.policyRewrite = policyRewrite;
    };

    test('says why notes are unavailable and names the repository setting', async ({ yak, page }) => {
        serveFrames(yak, { app: appHtml(false) });
        await yak.open('thread/files/preview', unready, previewTab);
        await expect(page.getByTestId('note-mode-toggle')).toBeDisabled();
        await expect(page.locator(unavailable)).toHaveCount(0);

        await page.clock.fastForward(5500);

        await expect(page.locator(unavailable)).toHaveAttribute('data-reason', 'not_ready');
        await expect(page.locator(unavailable)).toContainText('Notes are not available on this app. Yak\'s notes script did not start in it, most likely because the app\'s content security policy allows scripts only by nonce.');
        await expect(page.getByTestId('app-notes-settings-link')).toHaveAttribute('href', '/repos/acme/widgets/settings/previews');
    });

    test('says only that the script did not start when the repository already allows the rewrite', async ({ yak, page }) => {
        serveFrames(yak, { app: appHtml(false) });
        await yak.open('thread/files/preview', (props) => unready(props, true), previewTab);

        await page.clock.fastForward(5500);

        await expect(page.locator(unavailable)).toContainText('Notes are not available on this app. Yak\'s notes script did not start in it.');
        await expect(page.locator(unavailable)).not.toContainText('content security policy');
        await expect(page.getByTestId('app-notes-settings-link')).toHaveCount(0);
    });

    test('recovers when the script starts late', async ({ yak, page }) => {
        const late = '<script>window.startNotes = function () { var tag = document.createElement("script"); tag.src = "/yak-notes.js"; tag.setAttribute("data-yak-parent", "http://yak.test"); document.head.appendChild(tag); };</script>';
        serveFrames(yak, { app: appHtml(false).replace('</head>', `${late}</head>`) });
        await yak.open('thread/files/preview', unready, previewTab);
        await page.clock.fastForward(5500);
        await expect(page.locator(unavailable)).toBeVisible();

        await frameOf(page).locator('body').evaluate(() => (window as unknown as { startNotes: () => void }).startNotes());

        await expect(page.locator(unavailable)).toHaveCount(0);
        await page.getByTestId('note-mode-toggle').click();
        await expect(page.getByTestId('note-mode-toggle')).toHaveAttribute('aria-pressed', 'true');
    });
});

test('shows the plain preview frame when notes on the running app are off for the install', async ({ yak, page }) => {
    await yak.open('thread/files/preview', (props) => void delete (props as { appNotes?: unknown }).appNotes, previewTab);

    await expect(page.getByTestId('preview-frame')).toBeVisible();
    await expect(page.getByTestId('output-stage')).toHaveCount(0);
    await expect(page.getByTestId('note-mode-toggle')).toHaveCount(0);
    await expect(page.locator(unavailable)).toHaveCount(0);
});

test.describe('desktop Safari', () => {
    test.use({ userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15' });

    test('says notes are not available and offers the new tab', async ({ yak, page }) => {
        await yak.open('thread/files/preview', undefined, previewTab);

        await expect(page.locator(unavailable)).toContainText('Notes on the running app are not available in Safari.');
        await expect(page.locator(unavailable)).toHaveAttribute('data-reason', 'safari');
        await expect(page.getByTestId('output-stage')).toHaveCount(0);
    });
});
