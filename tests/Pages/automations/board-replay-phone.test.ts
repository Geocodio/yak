import { expect, test } from '../support/yak.ts';

test.describe('replaying a run on the board', () => {
    test('the button of a run detail replays that run and lights the boxes it reached', async ({ yak, page }) => {
        const saved = await yak.open('automation-board/fortnight');
        const run = saved.props.runs.find((one: { threads: unknown[] }) => one.threads.length > 0);

        await page.getByTestId(`run-cell-${run.id}`).click();
        await page.getByTestId('run-replay').click();

        await expect(page.getByTestId('board-replay')).toHaveText('Stop the replay');
        await expect(page.getByTestId('replay-caption')).not.toHaveText('');
        await expect(page.getByTestId('box-when')).toHaveAttribute('data-dim', 'false');
    });

    test('under Reduce Motion it shows the end state at once and keeps it until stopped', async ({ yak, page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        const saved = await yak.open('automation-board/fortnight');
        const run = saved.props.runs.find((one: { threads: unknown[] }) => one.threads.length > 0);

        await page.getByTestId(`run-cell-${run.id}`).click();
        await page.getByTestId('run-replay').click();

        await expect(page.getByTestId('box-prompt')).toHaveAttribute('data-dim', 'false');
        await expect(page.getByTestId('box-threads')).toHaveAttribute('data-dim', 'false');
        await expect(page.getByTestId('board-replay')).toHaveText('Stop the replay');
        await page.getByTestId('board-replay').click();
        await expect(page.getByTestId('box-threads')).toHaveAttribute('data-dim', 'false');
        await expect(page.getByTestId('board-replay')).not.toHaveText('Stop the replay');
    });
});

test.describe('the board on a phone', () => {
    test('is one column with a down arrow between the groups and no sideways scroll', async ({ yak, page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await yak.open('automation-board/fortnight');

        await expect(page.getByTestId('board-grid')).toHaveAttribute('data-stacked', 'true');
        await expect(page.getByTestId('stack-arrow').first()).toBeVisible();
        expect(await page.getByTestId('stack-arrow').count()).toBeGreaterThanOrEqual(3);
        await expect(page.locator('[data-testid="stack-arrow"][data-kind="both"]')).toHaveCount(1);

        const when = await page.getByTestId('box-when').boundingBox();
        const prompt = await page.getByTestId('box-prompt').boundingBox();
        const threads = await page.getByTestId('box-threads').boundingBox();
        expect(prompt!.y).toBeGreaterThan(when!.y);
        expect(threads!.y).toBeGreaterThan(prompt!.y);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });

    test('opens a box as a sheet over the whole screen', async ({ yak, page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await yak.open('automation-board/fortnight');

        await page.getByTestId('box-prompt').click();
        const box = await page.getByTestId('inspector').boundingBox();
        expect(box!.width).toBeGreaterThanOrEqual(388);
        expect(box!.height).toBeGreaterThanOrEqual(840);
    });

    test('keeps three columns and no arrows on a wide screen', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 900 });
        await yak.open('automation-board/fortnight');

        await expect(page.getByTestId('board-grid')).toHaveAttribute('data-stacked', 'false');
        await expect(page.getByTestId('stack-arrow')).toHaveCount(0);
    });
});
