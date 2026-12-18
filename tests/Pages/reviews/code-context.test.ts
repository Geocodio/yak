import { expect, test } from '../support/yak.ts';

/* What the range endpoint sends is checked in tests/Feature/Threads/ThreadReviewCodeTest.php, the touch and marker rules in rangeTouches.test.mjs and inlineMarkers.test.mjs. */
const CONTROLLER = 'app/Http/Controllers/UsageExportController.php';
const RANGE = '/threads/thread01/reviews/214/range';

test('says a review is out of date and opens the commits since it, with the touched findings, from the bar and the conversation', async ({ yak, page }) => {
    await yak.open('thread/reviews/code-context');

    await expect(page.getByTestId('review-bar-status')).toContainText("New commits since Yak's review. Some findings may be out of date.");
    await expect(page.getByTestId('review-line-214')).toContainText('Out of date');
    await expect(page.getByTestId('review-commits-line')).toContainText("New commits on #214 · after Yak's review");
    await page.getByTestId('review-bar-view-changes').click();

    await expect(page.getByTestId('range-title')).toHaveText("Changes since Yak's review · a41c9e2 → 9f3c1d0 · +4 −2");
    await expect(page.getByTestId('range-commit')).toHaveCount(2);
    await expect(page.getByTestId('range-commit').first()).toContainText('Stream the export instead of loading it');
    await expect(page.getByTestId('range-commit').first()).toContainText('jane · 1h ago');
    await expect(page.getByTestId('range-touches-title')).toHaveText('Touches 2 of 4 open findings');
    await expect(page.getByTestId('range-touch-1')).toContainText('changed near this finding');
    await expect(page.getByTestId('range-touch-2')).toContainText('file changed, lines untouched');
    await expect(page.getByTestId('range-untouched')).toHaveText("2 other open findings are in files these commits don't touch.");

    const range = page.getByTestId('review-range-view');
    await expect(range.getByTestId('changes-file-card')).toHaveCount(3);
    await expect(range.locator(`[data-file-key="${CONTROLLER}"]`).getByTestId('changes-diff-viewer')).toContainText('UsageDay::query()');
    await expect(range.locator(`[data-file-key="${CONTROLLER}"]`).getByTestId('review-finding-marker')).toHaveAttribute('data-finding-id', '1');

    // A finding opens in the Review tab.
    await page.getByTestId('range-touch-1').click();
    await expect(page.getByTestId('review-detail-finding:1')).toBeVisible();

    await page.getByTestId('review-commits-view').click();
    await expect(range).toBeVisible();
    await page.getByTestId('range-back').click();
    await expect(range).toHaveCount(0);
    await expect(page.getByTestId('changes-summary')).toContainText('3 files changed');
});

test('shows a skeleton while GitHub is read, says when it could not be reached, and shows the range after a retry', async ({ yak, page }) => {
    let ready: unknown;
    await yak.open('thread/reviews/code-context', undefined, undefined, (opened) => {
        ready = opened.answers?.[RANGE];
        opened.answers = { ...opened.answers, [RANGE]: { state: 'loading', data: null, updatedAt: null, error: null } };
    });
    await page.getByTestId('review-commits-view').click();

    await expect(page.getByTestId('range-loading')).toBeVisible();

    yak.answers[RANGE] = { state: 'unreachable', data: null, updatedAt: null, error: 'GitHub did not answer.' };
    await page.clock.fastForward(3000);
    await expect(page.getByTestId('range-unreachable')).toContainText('Could not load the commits from GitHub');

    yak.answers[RANGE] = ready;
    await page.getByTestId('range-unreachable').getByRole('button', { name: 'Retry' }).click();
    await expect(page.getByTestId('range-commit')).toHaveCount(2);
});
