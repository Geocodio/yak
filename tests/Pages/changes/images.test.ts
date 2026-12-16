import { expect, test, type Yak } from '../support/yak.ts';

const square = (size: number, color: string) => `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}"><rect width="${size}" height="${size}" fill="${color}"/></svg>`;
const file = (id: number, path: string, status: string, isBinary = true, sizeBytes: number | null = null) => ({ id, repo: 'acme/app', path, oldPath: null, status, additions: null, deletions: null, isBinary, sizeBytes, isTooLarge: false });

/** The saved diff gets image files, and the server answers each image with a small picture of its own size. */
async function openImages(yak: Yak, page: import('playwright/test').Page, files: ReturnType<typeof file>[], pictures: Record<string, string | { size: number }> = {}): Promise<void> {
    await yak.open('thread/changes/diff');
    yak.answers['/threads/thread01/diff'].diff.files = files;
    yak.answer('GET', '/threads/thread01/files/image', ({ query }) => {
        const picture = pictures[`${query.side}:${query.path}`];

        if (picture === undefined) {
            return { status: 404, json: {} };
        }

        return typeof picture === 'string' ? { body: picture, contentType: 'image/svg+xml' } : { json: { state: 'too_large', size: picture.size } };
    });
    await page.getByTestId('thread-dock-toggle-files').click();
}

test('compares a changed image side by side, then by swipe and onion skin, with its facts in the header', async ({ yak, page }) => {
    await openImages(yak, page, [{ ...file(1, 'public/favicon.png', 'modified') }], { 'before:public/favicon.png': square(32, '#4a6580'), 'after:public/favicon.png': square(64, '#c4643a') });

    const card = page.getByTestId('changes-file-card');
    await expect(card.getByTestId('changes-image-meta')).toContainText('PNG · 32×32 → 64×64');
    await expect(card.getByTestId('image-before')).toContainText('32×32');
    await expect(card.getByTestId('image-after')).toContainText('64×64');
    await expect(card.getByTestId('image-mode-side')).toHaveAttribute('aria-pressed', 'true');

    await card.getByTestId('image-mode-swipe').click();
    await expect(card.getByTestId('image-swipe')).toBeVisible();
    await expect(card.getByTestId('image-before')).toHaveCount(0);

    await card.getByTestId('image-mode-onion').click();
    await card.getByTestId('image-onion-range').fill('25');
    await expect(card.getByTestId('image-onion')).toBeVisible();
    await expect(card).toContainText('25%');
});

test('shows only the after side of an added image and only the before side of a deleted one', async ({ yak, page }) => {
    await openImages(yak, page, [file(1, 'a/new.png', 'added'), file(2, 'a/old.gif', 'deleted')], { 'after:a/new.png': square(256, '#3e8e38'), 'before:a/old.gif': square(64, '#c93f3b') });

    const [added, deleted] = [page.getByTestId('changes-file-card').nth(0), page.getByTestId('changes-file-card').nth(1)];
    await expect(added.getByTestId('image-after')).toBeVisible();
    await expect(added.getByTestId('image-before')).toHaveCount(0);
    await expect(added.getByTestId('changes-image-status')).toHaveText('Added');
    await expect(added.getByTestId('changes-image-meta')).toContainText('PNG · 256×256');
    await expect(deleted.getByTestId('image-before')).toBeVisible();
    await expect(deleted.getByTestId('image-after')).toHaveCount(0);
    await expect(deleted.getByTestId('changes-image-status')).toHaveText('Deleted');
    await expect(page.getByTestId('image-mode-side')).toHaveCount(0);
});

test('says a binary file that is not an image is binary, and an image over the cap is too large with a link to the raw file', async ({ yak, page }) => {
    await openImages(yak, page, [file(1, 'data/blob.bin', 'modified', true, 49_152), file(2, 'big/photo.png', 'added')], { 'after:big/photo.png': { size: 12_582_912 } });

    await expect(page.getByTestId('changes-file-card').nth(0)).toContainText('Binary file, 48.0 KB');
    await expect(page.getByTestId('changes-file-card').nth(0).getByTestId('image-diff')).toHaveCount(0);
    await expect(page.getByTestId('changes-file-card').nth(0)).not.toContainText('+0');
    const large = page.getByTestId('changes-file-card').nth(1);
    await expect(large.getByTestId('image-too_large')).toContainText('Image too large to preview (12 MB)');
    await expect(large.getByTestId('image-open-raw')).toHaveAttribute('href', /\/threads\/thread01\/files\/image\?scope=repo&path=big%2Fphoto\.png&side=after&repo=acme%2Fapp/);
});
