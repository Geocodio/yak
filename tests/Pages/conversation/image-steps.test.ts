import type { Page } from 'playwright/test';
import { pngBase64 } from '../composer/helpers.ts';
import { expect, test } from '../support/yak.ts';

type Yak = Parameters<Parameters<typeof test>[2]>[0]['yak'];

const image = (name: string) => ({ url: `/threads/thread01/step-images/${name}.png`, width: 800, height: 450 });

/** Opens the thread, lets Claude read an image in it and opens the row of that step. */
async function openRead(yak: Yak, page: Page, result: object) {
    await yak.open('thread/conversation/solo');
    await expect(page.getByTestId('thread-event-state')).toHaveAttribute('data-status', 'live');
    yak.append('entry', { role: 'assistant', messageId: 'm-read', blocks: [{ type: 'tool_use', id: 'toolu_read', name: 'Read', input: { file_path: '/workspace/public/mountain.png' } }] });
    yak.append('entry', { role: 'tool_result', toolUseId: 'toolu_read', isError: false, text: '', ...result });

    const row = page.getByTestId('step-row').filter({ hasText: 'mountain.png' });

    await expect(page.getByTestId('thread-steps').last().or(row).first()).toBeVisible();
    if (!(await row.isVisible())) {
        await page.getByTestId('thread-steps-toggle').last().click();
    }
    await row.locator('summary').click();

    return row;
}

test('an image that Claude read holds its place while it loads, and opens full size', async ({ yak, page }) => {
    let arrive = () => {};
    const arrived = new Promise<void>((resolve) => (arrive = resolve));
    await page.route('**/step-images/*', async (route) => {
        await arrived;
        await route.fulfill({ body: Buffer.from(pngBase64, 'base64'), contentType: 'image/png' });
    });
    const row = await openRead(yak, page, { images: [image('mountain')] });
    const picture = row.getByRole('button', { name: 'Open /workspace/public/mountain.png full size' });

    await expect(picture).toHaveAttribute('aria-busy', 'true');
    await expect(row).not.toContainText('No output.');
    const loading = await picture.boundingBox();
    expect(loading?.height).toBeGreaterThan(100);
    expect(loading?.height).toBeLessThanOrEqual(320);

    arrive();
    await expect(picture).toHaveAttribute('aria-busy', 'false');
    expect((await picture.boundingBox())?.height).toBe(loading?.height);

    await picture.click();
    await expect(page.getByTestId('media-lightbox').getByRole('img')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('media-lightbox')).toHaveCount(0);
    await expect(picture).toBeVisible();
});

test('several images stand under the text of the step, and one that is gone says so', async ({ yak, page }) => {
    await page.route('**/step-images/*', (route) => (route.request().url().includes('gone') ? route.fulfill({ status: 404 }) : route.fulfill({ body: Buffer.from(pngBase64, 'base64'), contentType: 'image/png' })));
    const row = await openRead(yak, page, { text: 'Took 2 screenshots.', images: [image('first'), image('gone')] });

    await expect(row).toContainText('Took 2 screenshots.');
    await expect(row.getByTestId('step-image')).toHaveCount(1);
    await expect(row).toContainText('This image is no longer available.');
});

test('a step without output still says so', async ({ yak, page }) => {
    const row = await openRead(yak, page, {});

    await expect(row).toContainText('No output.');
    await expect(row.getByTestId('step-images')).toHaveCount(0);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('an image fits the width of its step', async ({ yak, page }) => {
        await page.route('**/step-images/*', (route) => route.fulfill({ body: Buffer.from(pngBase64, 'base64'), contentType: 'image/png' }));
        const row = await openRead(yak, page, { images: [image('mountain')] });
        const box = await row.getByTestId('step-image').boundingBox();

        expect((box?.x ?? 0) + (box?.width ?? 0)).toBeLessThan(390);
        expect((box?.width ?? 0) / (box?.height ?? 1)).toBeCloseTo(800 / 450, 1);
    });
});
