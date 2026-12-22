import { expect, test } from '../support/yak.ts';
import { boxOf } from './helpers.ts';

/* The iPhone Duo: 466 px wide folded, 669 px unfolded and upright, 951 px unfolded on its side. */
const folded = { width: 466, height: 678 };
const upright = { width: 669, height: 902 };
const sideways = { width: 951, height: 620 };

test.describe('a thread on a phone that folds', () => {
    test.use({ viewport: sideways, isMobile: true, hasTouch: true });

    test('shows the conversation beside the files when it is unfolded on its side', async ({ yak, page }) => {
        await yak.open('thread/phone/changes', undefined, '/threads/thread01#panel=files');
        await expect(page.getByTestId('thread-phone-tabs')).toBeHidden();
        const composer = page.getByTestId('thread-composer');
        const files = page.getByTestId('files-view');
        // The panel slides in; its last place is what counts.
        await expect.poll(async () => (await boxOf(files)).x - (await boxOf(composer)).x - (await boxOf(composer)).width).toBeGreaterThanOrEqual(-0.5);
        expect((await boxOf(composer)).width).toBeGreaterThan(300);
        expect((await boxOf(files)).width).toBeGreaterThan(400);
        await expect(page.getByTestId('thread-title-edit')).toBeVisible();
    });

    test('keeps the whole title beside the thread list', async ({ yak, page }) => {
        await yak.open('thread/phone/changes');
        const title = page.getByTestId('thread-title-edit');
        await expect(title).toBeVisible();
        expect(await title.evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
    });

    test('keeps the typed text, and turns to tabs, when it is folded or held upright', async ({ yak, page }) => {
        await yak.open('thread/phone/changes');
        const input = page.getByTestId('thread-composer-input');
        await input.fill('Half a thought');

        for (const size of [upright, folded, sideways]) {
            await page.setViewportSize(size);
            await expect(input).toHaveValue('Half a thought');
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        }

        await page.setViewportSize(folded);
        await input.blur();
        await expect(page.getByTestId('thread-phone-tabs')).toBeVisible();
    });
});
