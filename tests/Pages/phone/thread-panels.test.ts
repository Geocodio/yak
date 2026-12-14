import { expect, test } from '../support/yak.ts';
import { boxOf } from './helpers.ts';

test.describe('sub-threads beside their parent', () => {
    test.use({ viewport: { width: 1440, height: 900 } });

    test('opens a sub-thread beside its parent in a frame of its own', async ({ yak, page }) => {
        yak.serve('thread/phone/frame');
        await yak.open('thread/phone/parent', undefined, '/threads/thread01#panel=thread:thread02');
        const frame = page.getByTestId('sub-thread-frame');
        await expect(frame).toBeVisible();
        expect(new URL((await frame.getAttribute('src')) as string, 'http://yak.test').search).toBe('?panel=1');
    });

    test('opens a sub-thread from its result row beside the parent', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1100, height: 800 });
        await yak.open('thread/phone/parent');
        yak.serve('thread/phone/frame');
        await page.getByTestId('child-result-toggle').click();
        await page.getByTestId('child-result-open').click();
        await expect(page.getByTestId('sub-thread-frame')).toBeVisible();
    });

    test('shows the sub-thread page with its sibling tabs and the main thread it belongs to', async ({ yak, page }) => {
        await yak.open('thread/phone/sub-thread');
        await expect(page.getByTestId('thread-header-meta')).toContainText('Part of Add team invites');
        await expect(page.getByTestId('sibling-tab-thread02')).toHaveAttribute('aria-current', 'page');
        await expect(page.getByTestId('sibling-tab-thread03')).toBeVisible();
    });

    test('renders the frame page without the thread list, with a compact header', async ({ yak, page }) => {
        await yak.open('thread/phone/frame');
        await expect(page.getByTestId('panel-frame-header')).toBeVisible();
        await expect(page.getByTestId('panel-frame-open-page')).toBeVisible();
        await expect(page.getByTestId('thread-list')).toHaveCount(0);
    });

    for (const [width, titleWidth, notice] of [[1024, 220, null], [1440, 1000, { kind: 'waiting_for_repository' }]] as const) {
        test(`the title of a sub-thread keeps its room in a header of ${width} px`, async ({ yak, page }) => {
            await page.setViewportSize({ width, height: 800 });
            await yak.open('thread/phone/sub-thread', (props) => {
                props.notice = notice as never;
            });
            await expect(page.getByTestId('thread-header-pr')).toBeVisible();
            const title = page.getByTestId('thread-title-edit');
            const [shown, whole] = await title.evaluate((element) => [element.clientWidth, element.scrollWidth]);
            expect(shown).toBeGreaterThanOrEqual(Math.min(whole, titleWidth));
            const row = page.getByTestId('thread-header').locator('> :first-child');
            await expect.poll(() => row.evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
            if (notice !== null) {
                await expect(page.getByTestId('thread-header')).toContainText('Waiting for repository setup');
            }
        });
    }

    test('keeps the rest of the header inside its row', async ({ yak, page }) => {
        await yak.open('thread/phone/sub-thread');
        const header = await boxOf(page.getByTestId('thread-header'));
        const title = await boxOf(page.getByTestId('thread-title-edit'));
        expect(title.x + title.width).toBeLessThanOrEqual(header.x + header.width);
    });
});
