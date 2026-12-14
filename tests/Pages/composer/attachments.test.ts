import { expect, test } from '../support/yak.ts';
import { addImage, pngBase64 } from './helpers.ts';

const open = (yak: Parameters<Parameters<typeof test>[2]>[0]['yak']) => yak.open('thread/composer/idle');

test.describe('the draft attachments', () => {
    test('attach a pasted screenshot with a preview and a token, and remove it with its token', async ({ yak, page }) => {
        await open(yak);
        const input = page.getByTestId('thread-composer-input');

        await addImage(page, 'paste');

        await expect(page.getByTestId('draft-attachment').locator('img')).toHaveAttribute('alt', /pasted-image-/);
        await expect(input).toHaveValue('[Image #1] ');
        await expect(page.locator('[data-testid="attachment-textarea-mirror"] [data-attachment-ref="Image #1"]')).toHaveText('[Image #1]');

        await page.getByTestId('draft-attachment').hover();
        await page.getByTestId('attachment-remove').click();

        await expect(page.getByTestId('draft-attachment')).toHaveCount(0);
        await expect(input).toHaveValue('');
    });

    test('open a pasted screenshot from its draft tile in the lightbox', async ({ yak, page }) => {
        await open(yak);
        await addImage(page, 'paste');

        await page.locator('[data-testid="draft-attachment"] button[aria-label^="View"]').click();
        await expect(page.getByTestId('media-lightbox')).toBeVisible();
        await page.getByTestId('media-lightbox').press('Escape');

        await expect(page.getByTestId('media-lightbox')).toHaveCount(0);
    });

    test('put tokens where the files were added, and Backspace removes a whole token and its file', async ({ yak, page }) => {
        await open(yak);
        const input = page.getByTestId('thread-composer-input');

        await input.pressSequentially('Before');
        await addImage(page, 'paste', 'before.png');
        await input.pressSequentially('after');
        await addImage(page, 'paste', 'after.png');
        await expect(input).toHaveValue('Before [Image #1] after [Image #2] ');
        await expect(page.getByTestId('draft-attachment')).toHaveCount(2);

        // One backspace eats the trailing space, the next the whole token.
        await input.press('Backspace');
        await input.press('Backspace');

        await expect(input).toHaveValue('Before [Image #1] after ');
        await expect(page.getByTestId('draft-attachment')).toHaveCount(1);
        await expect(page.locator('[data-testid="draft-attachment"][data-reference="Image #1"]')).toBeVisible();
    });

    test('highlight a token when its tile is hovered, and a tile when its token is hovered', async ({ yak, page }) => {
        await open(yak);
        await addImage(page, 'paste', 'one.png');
        await addImage(page, 'paste', 'two.png');
        const mirror = (reference: string) => page.locator(`[data-testid="attachment-textarea-mirror"] [data-attachment-ref="${reference}"]`);
        const tile = (reference: string) => page.locator(`[data-testid="draft-attachment"][data-reference="${reference}"]`);

        await tile('Image #2').hover();
        await expect(mirror('Image #2')).toHaveAttribute('data-highlighted', '');
        await expect(mirror('Image #1')).not.toHaveAttribute('data-highlighted', '');

        // The chips sit behind the textarea, so a pointer resting on one arrives as a mouse move on the textarea.
        const box = (await mirror('Image #1').boundingBox())!;
        await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
        await expect(tile('Image #1')).toHaveAttribute('data-highlighted', '');
        await expect(tile('Image #2')).not.toHaveAttribute('data-highlighted', '');
    });

    test('attach a dropped file and a file from the picker', async ({ yak, page }) => {
        await open(yak);

        await addImage(page, 'drop', 'mockup.png', '[data-testid="thread-composer"] .relative');
        await page.getByTestId('attachment-input').setInputFiles({ name: 'trace.log', mimeType: 'text/plain', buffer: Buffer.from('Stack trace') });

        await expect(page.getByTestId('draft-attachment')).toHaveCount(2);
        await expect(page.getByTestId('draft-attachments')).toContainText('trace.log');
    });

    test('bring a deleted token and its file back on undo', async ({ yak, page }) => {
        await open(yak);
        const input = page.getByTestId('thread-composer-input');
        await addImage(page, 'paste', 'keep-me.png');
        await input.press('Backspace');
        await input.press('Backspace');
        await expect(input).toHaveValue('');
        await expect(page.getByTestId('draft-attachment')).toHaveCount(0);

        await input.press('ControlOrMeta+z');

        await expect(input).toHaveValue('[Image #1]');
        await expect(page.locator('[data-testid="draft-attachment"][data-reference="Image #1"]')).toBeVisible();
    });

    test('number new labels after the files already in the conversation', async ({ yak, page }) => {
        await yak.open('thread/composer/idle', (props) => {
            props.composer.nextAttachmentNumber = 3;
        });

        await addImage(page, 'paste', 'third.png');

        await expect(page.getByTestId('thread-composer-input')).toHaveValue('[Image #3] ');
    });

    test('bring back the same attachment and label when an image that was just removed is pasted again', async ({ yak, page }) => {
        await open(yak);
        const input = page.getByTestId('thread-composer-input');
        await addImage(page, 'paste');
        await input.press('Backspace');
        await input.press('Backspace');
        await expect(page.getByTestId('draft-attachment')).toHaveCount(0);

        // Each paste builds a new File with a new name and timestamp; only the bytes match.
        await addImage(page, 'paste');

        await expect(input).toHaveValue('[Image #1] ');
        await expect(page.getByTestId('draft-attachment')).toHaveCount(1);
        await expect(page.locator('[data-testid="draft-attachment"][data-reference="Image #1"]')).toBeVisible();
    });

    test('add another token, not a copy, when an image that is already attached is pasted again', async ({ yak, page }) => {
        await open(yak);
        const input = page.getByTestId('thread-composer-input');
        await addImage(page, 'paste');
        await input.pressSequentially('and again');

        await addImage(page, 'paste');

        await expect(input).toHaveValue('[Image #1] and again [Image #1] ');
        await expect(page.getByTestId('draft-attachment')).toHaveCount(1);
    });
});

test.describe('a token in the text', () => {
    async function openWithToken(yak: Parameters<typeof open>[0], page: import('playwright/test').Page) {
        await open(yak);
        const input = page.getByTestId('thread-composer-input');
        await input.pressSequentially('Hi');
        await addImage(page, 'paste', 'shot.png');
        await input.pressSequentially('there');
        await expect(input).toHaveValue('Hi [Image #1] there');

        return input;
    }
    const selection = (page: import('playwright/test').Page) => page.evaluate(() => {
        const textarea = document.querySelector('[data-testid="thread-composer-input"]') as HTMLTextAreaElement;

        return [textarea.selectionStart, textarea.selectionEnd];
    });
    const place = (page: import('playwright/test').Page, position: number) => page.evaluate((caret) => (document.querySelector('[data-testid="thread-composer-input"]') as HTMLTextAreaElement).setSelectionRange(caret, caret), position);

    test('is selected whole when it is clicked', async ({ yak, page }) => {
        await openWithToken(yak, page);

        await page.evaluate(() => {
            const textarea = document.querySelector('[data-testid="thread-composer-input"]') as HTMLTextAreaElement;
            const rect = document.querySelector('[data-testid="attachment-textarea-mirror"] [data-attachment-ref="Image #1"]')!.getBoundingClientRect();
            textarea.focus();
            textarea.setSelectionRange(7, 7);
            textarea.dispatchEvent(new MouseEvent('mouseup', { clientX: rect.left + rect.width / 2, clientY: rect.top + rect.height / 2, bubbles: true }));
        });

        await expect.poll(() => selection(page)).toEqual([3, 13]);
    });

    test('is selected and deselected in one step with Shift and the arrow keys', async ({ yak, page }) => {
        const input = await openWithToken(yak, page);

        // Moving left from after the token.
        await place(page, 13);
        for (const [key, expected] of [['Left', [3, 13]], ['Left', [2, 13]], ['Right', [3, 13]], ['Right', [13, 13]]] as const) {
            await input.press(`Shift+Arrow${key}`);
            await expect.poll(() => selection(page)).toEqual(expected);
        }

        // Moving right from before it.
        await place(page, 3);
        for (const [key, expected] of [['Right', [3, 13]], ['Right', [3, 14]], ['Left', [3, 13]], ['Left', [3, 3]]] as const) {
            await input.press(`Shift+Arrow${key}`);
            await expect.poll(() => selection(page)).toEqual(expected);
        }
    });
});

test.describe('the files of a sent message', () => {
    test.beforeEach(async ({ yak }) => {
        const sent = (id: number) => new RegExp(`/task-attachments/${id}$`);
        const open = { 'access-control-allow-origin': '*' };
        yak.answer('GET', sent(1), { body: Buffer.from(pngBase64, 'base64').toString('latin1'), contentType: 'image/png', headers: open });
        yak.answer('GET', sent(2), { body: 'TypeError: x is undefined', contentType: 'text/plain', headers: open });
        yak.answer('GET', sent(3), { body: "<?php\n\nfunction total($items) {\n    return array_sum($items); // cents\n}\necho total([1, 2]);", contentType: 'text/plain', headers: open });
    });

    test('show as thumbnails linked to their labels, and the image opens in the lightbox', async ({ yak, page }) => {
        await yak.open('thread/composer/files');
        const label = page.locator('[data-testid="thread-conversation-scroller"] [data-attachment-ref="Image #1"]');

        await expect(page.getByTestId('sent-attachment-1').locator('img')).toBeVisible();
        await expect(page.getByTestId('sent-attachment-2')).toContainText('worker.log');
        await label.hover();
        await expect(page.getByTestId('sent-attachment-1')).toHaveAttribute('data-highlighted', '');
        await label.click();
        await expect(page.getByTestId('media-lightbox')).toBeVisible();
        await page.getByTestId('media-lightbox').press('Escape');

        await expect(page.getByTestId('media-lightbox')).toHaveCount(0);
    });

    test('show a text file in the lightbox and close it on a click outside the content', async ({ yak, page }) => {
        await yak.open('thread/composer/files');

        await page.getByTestId('sent-attachment-2').locator('button').click();

        await expect(page.getByTestId('media-lightbox-text')).toContainText('TypeError: x is undefined');
        await expect(page.getByTestId('media-lightbox-language')).toContainText('Plain text · 1 lines');
        await expect(page.getByTestId('media-lightbox-download')).toBeVisible();

        // A click on the stage itself (not the preview inside it) is the dimmed space.
        await page.getByTestId('media-lightbox-stage').click({ position: { x: 4, y: 4 } });

        await expect(page.getByTestId('media-lightbox')).toHaveCount(0);
    });

    test('preview a code file read-only with highlighting picked from the extension', async ({ yak, page }) => {
        await yak.open('thread/composer/files');

        await page.getByTestId('sent-attachment-3').locator('button').click();

        await expect(page.getByTestId('media-lightbox-language')).toContainText('PHP · 6 lines');
        await expect(page.getByTestId('media-lightbox-code')).toContainText('function total');
        // The highlighter loads after the code shows; highlighted tokens are wrapped in spans, unhighlighted text is bare.
        await expect.poll(() => page.locator('[data-testid="media-lightbox-code"] .cm-line span').allTextContents()).toEqual(expect.arrayContaining(['function', '$items', '// cents']));

        const code = page.locator('[data-testid="media-lightbox-code"] .cm-content');
        const before = await code.textContent();
        await code.click();
        await page.keyboard.press('q');

        await expect(code).toHaveText(before as string);
        expect(before).not.toContain('q');
    });
});
