import type { AskMessage, AskPicture } from '@/types/ask';
import { expect, test, type Yak } from '../support/yak.ts';

/* Answers with pictures: drawings in the colors of the page, and screenshots. */

const drawing = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 250"><rect x="40" y="40" width="200" height="80" fill="var(--accent-soft)" stroke="var(--accent)"/><text x="60" y="85" font-size="16">Invoice</text></svg>';
const PICTURE = /^\/ask\/pictures\/\d+$/;
const invoices = (yak: Yak): AskMessage => yak.answers['/ask/messages'].messages.find((message: AskMessage) => message.pictures.length > 0);
const pictures = (yak: Yak): AskPicture[] => invoices(yak).pictures;

test('an answer shows its pictures in their order, and one opens large', async ({ yak, page }) => {
    yak.answer('GET', PICTURE, { body: drawing, contentType: 'image/svg+xml' });
    await yak.open('ask/home');
    await page.keyboard.press('Control+j');
    const shown = page.getByTestId('ask-picture');
    await expect(shown).toHaveCount(2);
    await expect(shown.first()).toHaveAttribute('data-state', 'shown');
    await expect(shown.last()).toHaveAttribute('data-state', 'shown');
    await expect(shown.locator('figcaption')).toHaveText(['How invoices go out', 'The invoices page']);

    await shown.first().getByRole('button', { name: 'Enlarge: How invoices go out' }).click();
    await expect(page.getByTestId('media-lightbox')).toBeVisible();
    const saved = page.waitForEvent('download');
    await page.getByTestId('media-lightbox-download').click();
    expect((await saved).suggestedFilename()).toBe('How invoices go out.svg');
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('media-lightbox')).toHaveCount(0);
    await expect(page.locator('.ask-page')).toHaveAttribute('inert', '');
});

test('a drawing has the colors and the font of the page, and follows another look', async ({ yak, page }) => {
    yak.answer('GET', PICTURE, { body: drawing, contentType: 'image/svg+xml' });
    await yak.open('ask/home');
    await page.keyboard.press('Control+j');
    const image = page.getByTestId('ask-picture').first().getByRole('img');
    await expect(image).toBeVisible();
    const light = await image.getAttribute('src');
    const painted = await page.evaluate(async (url) => (await fetch(url as string)).text(), light);
    expect(painted).toMatch(/--accent:\s*(light-dark\()?#b45c35/);
    expect(painted).toContain('src:url(data:');
    await page.emulateMedia({ colorScheme: 'dark' });
    await expect(image).not.toHaveAttribute('src', light as string);
    await expect(page.getByTestId('ask-picture').first()).toHaveAttribute('data-state', 'shown');
});

test('a drawing that could run something never shows', async ({ yak, page }) => {
    yak.answer('GET', PICTURE, { body: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 250"><g onload="alert(1)"/></svg>', contentType: 'image/svg+xml' });
    await yak.open('ask/home');
    await page.keyboard.press('Control+j');
    await expect(page.getByTestId('ask-picture-failed').first()).toContainText('How invoices go out');
});

test('a picture keeps its place while it loads, says when it does not come, and tries again', async ({ yak, page }) => {
    let release = (): void => undefined;
    const held = new Promise<void>((resolve) => { release = resolve; });
    yak.answer('GET', PICTURE, async () => {
        await held;

        return { status: 500, body: '' };
    });
    await yak.open('ask/home');
    await page.keyboard.press('Control+j');
    await expect(page.getByTestId('ask-picture').first()).toHaveAttribute('data-state', 'waiting');
    const box = await page.getByTestId('ask-picture').first().getByRole('button').boundingBox();
    expect(Math.round(((box?.width ?? 0) / (box?.height ?? 1)) * 100)).toBe(256);
    release();
    await expect(page.getByTestId('ask-picture-failed')).toHaveCount(2);
    await expect(page.getByTestId('ask-picture-failed').first()).toContainText('How invoices go out');
    yak.answer('GET', PICTURE, { body: drawing, contentType: 'image/svg+xml' });
    await page.getByTestId('ask-picture-failed').first().getByRole('button', { name: 'Try again' }).click();
    await page.getByTestId('ask-picture-failed').last().getByRole('button', { name: 'Try again' }).click();
    await expect(page.getByTestId('ask-picture').first()).toHaveAttribute('data-state', 'shown');
    await expect(page.getByTestId('ask-picture-failed')).toHaveCount(0);
});

test('while Yak writes, a new picture has its place, and an image from elsewhere never loads', async ({ yak, page }) => {
    await yak.open('ask/home', undefined, undefined, (saved) => {
        const message = saved.answers!['/ask/messages'].messages.at(-1);
        Object.assign(message, { state: 'running', answerHtml: null, answer: 'Here it is.\n\n![A new one](/ask/pictures/999)\n\n![x](https://example.com/a.png?secret=1)\n\nDone.' });
    });
    await page.keyboard.press('Control+j');
    await expect(page.getByTestId('ask-picture-to-come')).toContainText('A new one');
    await expect(page.getByTestId('ask-exchange').last()).toContainText('Done.');
    expect(yak.sent.filter((sent) => sent.path.includes('example.com'))).toEqual([]);
});

test('an answer can show an earlier picture again and take it along, and says when one is gone', async ({ yak, page }) => {
    yak.answer('GET', PICTURE, { body: drawing, contentType: 'image/svg+xml' });
    await yak.open('ask/home', undefined, undefined, (saved) => {
        const { messages } = saved.answers!['/ask/messages'] as { messages: AskMessage[] };
        const [{ id }] = messages.flatMap((message) => message.pictures);
        const line = (picture: number) => `<p><img src="/ask/pictures/${picture}" alt="The drawing" /></p>`;
        Object.assign(messages.at(-1)!, { answer: `Again:\n\n![The drawing](/ask/pictures/${id})\n\n![The drawing](/ask/pictures/999)`, answerHtml: `<p>Again:</p>${line(id)}${line(999)}` });
    });
    await page.keyboard.press('Control+j');
    const last = page.getByTestId('ask-exchange').last();
    await expect(last.getByTestId('ask-picture')).toHaveAttribute('data-state', 'shown');
    await expect(last.getByTestId('ask-picture-gone')).toContainText('The picture “The drawing” is gone.');
    await expect(last.getByTestId('ask-picture-to-come')).toHaveCount(0);
    await last.getByTestId('ask-make-thread').click();
    await expect(last.getByRole('checkbox', { name: 'How invoices go out' })).toBeChecked();
});

test('ticked pictures go along to the thread, the drawing as it looks here', async ({ yak, page }) => {
    yak.answer('GET', PICTURE, { body: drawing, contentType: 'image/svg+xml' });
    await yak.open('ask/home');
    const form: Record<string, string> = {};
    await page.exposeFunction('sawForm', (name: string, value: string) => { form[name] = (form[name] ?? '') + value; });
    await page.evaluate(() => {
        const append = FormData.prototype.append;
        FormData.prototype.append = function (this: FormData, name: string, value: string | Blob, file?: string) {
            void (window as unknown as { sawForm: (name: string, value: string) => void }).sawForm(name, typeof value === 'string' ? `${value};` : `${value.type} ${value.size > 500}`);
            append.apply(this, (file === undefined ? [name, value] : [name, value, file]) as never);
        } as typeof append;
    });
    yak.answer('POST', '/ask/threads', () => ({ status: 201, json: { message: { ...invoices(yak), thread: { id: 'newone01', title: 'Fix it', url: '/threads/newone01', label: 'Working', tone: 'info', repo: 'acme/app', isPrivate: true } } } }));
    await page.keyboard.press('Control+j');
    await page.locator('article', { hasText: 'When do we send the invoices?' }).getByTestId('ask-make-thread').click();
    await expect(page.getByTestId('ask-draft-fact').filter({ has: page.locator('.ask-thumb img') })).toHaveCount(2);
    await page.getByRole('checkbox', { name: 'The invoices page' }).click();
    await page.getByTestId('ask-draft-start').click();
    await expect(page.locator('article', { hasText: 'When do we send the invoices?' }).getByTestId('ask-thread')).toContainText('acme/app · only you');

    const [{ id }] = pictures(yak);
    expect(form['pictures[]']).toBe(`${id};`);
    expect(form[`drawings[${id}]`]).toBe('image/png true');
    expect(form.description).toContain('- [Image #1] How invoices go out');
    expect(form.description).not.toContain('The invoices page');
});
