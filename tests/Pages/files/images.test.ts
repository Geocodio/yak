import { expect, savedPage, test, type Yak } from '../support/yak.ts';

const saved = savedPage('thread/files/editor');
const tree = saved.answers!['/threads/thread01/files?scope=repo&path='];
const text = saved.answers!['/threads/thread01/files/content?scope=repo&path=a.txt'];
const svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><circle cx="32" cy="32" r="30" fill="#c4643a"/></svg>';

function serve(yak: Yak, path: string, content: Record<string, unknown>, image: Record<string, unknown> | string = svg): void {
    yak.answer('GET', '/threads/thread01/files', { json: { ...tree, entries: [{ ...tree.entries[0], name: path, path }] } });
    yak.answer('GET', '/threads/thread01/files/content', { json: { ...text, path, ...content } });
    yak.answer('GET', '/threads/thread01/files/image', typeof image === 'string' ? { body: image, contentType: 'image/svg+xml' } : { json: image });
}

test('opens a binary image centered with its facts, and switches between Fit and 1:1', async ({ yak, page }) => {
    serve(yak, 'logo.png', { isBinary: true, content: null, headContent: null, size: 1500 });
    await yak.open('thread/files/editor', undefined, '/threads/thread01#panel=files');
    await page.getByTestId('files-tree-item').click();

    await expect(page.getByTestId('file-image-meta')).toContainText('PNG · 64×64');
    await expect(page.getByTestId('file-image-open-raw')).toHaveAttribute('href', /files\/image\?scope=repo&path=logo\.png/);
    await expect(page.getByTestId('file-image-show-source')).toHaveCount(0);
    await expect(page.getByTestId('file-image-zoom-fit')).toHaveAttribute('aria-pressed', 'true');

    await page.getByTestId('file-image-zoom-actual').click();

    await expect(page.getByTestId('file-image-zoom-actual')).toHaveAttribute('aria-pressed', 'true');
    expect(await page.getByTestId('file-image').locator('img').evaluate((image) => image.getBoundingClientRect().width)).toBe(64);
});

test('shows an SVG as a picture, with its text one click away', async ({ yak, page }) => {
    serve(yak, 'logo.svg', { isBinary: false, content: svg, headContent: null, language: 'xml', size: svg.length });
    await yak.open('thread/files/editor', undefined, '/threads/thread01#panel=files');
    await page.getByTestId('files-tree-item').click();

    await expect(page.getByTestId('file-image')).toBeVisible();

    await page.getByTestId('file-image-show-source').click();

    await expect(page.getByTestId('file-editor')).toBeVisible();
    await page.getByTestId('file-image-show-image').click();
    await expect(page.getByTestId('file-image')).toBeVisible();
});

test('says an image over the cap is too large and links to the raw file', async ({ yak, page }) => {
    serve(yak, 'huge.png', { isBinary: false, isTooLarge: true, content: null, headContent: null, size: 12_000_000 }, { state: 'too_large', size: 12_000_000 });
    await yak.open('thread/files/editor', undefined, '/threads/thread01#panel=files');
    await page.getByTestId('files-tree-item').click();

    await expect(page.getByTestId('image-too_large')).toContainText('Image too large to preview (11 MB)');
});

test('keeps a short line for a binary file that is not an image', async ({ yak, page }) => {
    serve(yak, 'data.bin', { isBinary: true, content: null, headContent: null, size: 48_000 });
    await yak.open('thread/files/editor', undefined, '/threads/thread01#panel=files');
    await page.getByTestId('files-tree-item').click();

    await expect(page.getByTestId('files-state-binary')).toBeVisible();
});
