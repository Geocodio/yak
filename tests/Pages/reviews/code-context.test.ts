import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

/* What the findings and range endpoints send is checked in tests/Feature/Threads/ThreadReviewCodeTest.php, the touch and marker rules in rangeTouches.test.mjs and inlineMarkers.test.mjs. */
const box = (page: Page) => page.getByTestId('review-finding-box');
const CONTROLLER = 'app/Http/Controllers/UsageExportController.php';
const RANGE = '/threads/thread01/reviews/214/range';

test('opens a finding in the code under its line, steps through the open findings and wraps around', async ({ yak, page }) => {
    await yak.open('thread/reviews/code-context');

    await expect(page.getByTestId('deep-review-card')).toContainText('Deep review finished on #214');
    await expect(page.getByTestId('deep-review-card')).toContainText('added 1 finding');
    await page.getByTestId('review-finding-open-1').click();

    await expect(page.getByTestId('files-view')).toHaveAttribute('data-mode', 'changed');
    await expect(box(page).getByTestId('finding-position')).toHaveText('Finding 1 of 4');
    await expect(box(page).getByTestId('finding-severity')).toHaveText('Must fix');
    await expect(box(page).getByTestId('finding-source')).toHaveText('· Yak');
    await expect(box(page).getByTestId('finding-location')).toHaveText(`${CONTROLLER}:41`);
    await expect(page.getByTestId(`changes-file-findings-${CONTROLLER}`)).toHaveText('1 finding');
    // The box sits inside the diff of that file, right under the line it points at.
    await expect(page.locator(`[data-file-key="${CONTROLLER}"]`).getByTestId('review-finding-box')).toBeVisible();
    // No Proof tab: no deep review candidate backs this finding. The body suggestion shows as a small diff.
    await expect(box(page).getByRole('tab')).toHaveText(['Proposed change', 'Discussion']);
    await expect(box(page).getByTestId('finding-change-diff')).toContainText('foreach ($query->lazy() as $row) {');
    await box(page).getByTestId('finding-tab-discussion').click();
    await expect(box(page).getByTestId('finding-discussion')).toContainText('Posted on GitHub as an inline comment');
    await expect(box(page).getByTestId('finding-github-link')).toHaveAttribute('href', 'https://github.com/acme/app/pull/214#discussion_r5101');

    await box(page).getByTestId('finding-next').click();
    await expect(box(page).getByTestId('finding-position')).toHaveText('Finding 2 of 4');
    await expect(page.locator('[data-file-key="routes/web.php"]').getByTestId('review-finding-box')).toBeVisible();
    // The finding it left shows as a small marker.
    await expect(page.locator('[data-testid="review-finding-marker"][data-finding-id="1"]')).toBeVisible();
    await expect(box(page).getByTestId('finding-source')).toHaveText('· Deep review');
    await expect(box(page).getByRole('tab')).toHaveText(['Proof', 'Proposed change', 'Discussion']);
    await expect(box(page).getByTestId('finding-proof')).toContainText('The route skips the team policy.');
    await expect(box(page).getByTestId('finding-proof')).toContainText('FAILED: expected 1, got 2');
    await box(page).getByTestId('finding-tab-change').click();
    await expect(box(page).getByTestId('finding-change-diff')).toContainText("->can('view', 'team')");
    await box(page).getByTestId('finding-tab-discussion').click();
    await expect(box(page).getByTestId('finding-thread')).toContainText('Can we gate this on the team policy?');

    // A line outside the changed lines sits above the file diff; a file the thread did not change gets a note.
    await box(page).getByTestId('finding-next').click();
    await expect(page.locator('[data-file-key="resources/js/pages/Usage/Index.tsx"]').getByTestId('review-finding-box')).toBeVisible();
    await expect(box(page).getByTestId('finding-note')).toHaveCount(0);
    await box(page).getByTestId('finding-next').click();
    await expect(box(page).getByTestId('finding-location')).toHaveText('app/Exports/UsageCsv.php:19');
    await expect(box(page).getByTestId('finding-note')).toHaveText("Not in this thread's changes: this is the file and line Yak reviewed.");
    await box(page).getByTestId('finding-next').click();
    await expect(box(page).getByTestId('finding-position')).toHaveText('Finding 1 of 4');

    await box(page).getByTestId('finding-close').click();
    await expect(box(page)).toHaveCount(0);
    await page.getByTestId('review-finding-marker').first().click();
    await expect(box(page)).toBeVisible();

    await page.getByTestId('deep-review-card').getByTestId('review-finding-open-2').click();
    await expect(box(page)).toHaveAttribute('data-finding-id', '2');
});

test('says a review is out of date and opens the commits since it, with the touched findings, from the Overview and the conversation', async ({ yak, page }) => {
    await yak.open('thread/reviews/code-context');

    await expect(page.getByTestId('review-yak-line-214')).toContainText('reviewed a41c9e2');
    await expect(page.getByTestId('review-stale-214')).toContainText('New commits since this review');
    await expect(page.getByTestId('review-retry-214')).toHaveText('Re-review');
    await expect(page.getByTestId('review-commits-line')).toContainText("New commits were pushed to #214 after Yak's review.");
    await page.getByTestId('review-view-changes-214').click();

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

    await page.getByTestId('range-touch-1').click();
    await expect(range).toHaveCount(0);
    await expect(box(page)).toHaveAttribute('data-finding-id', '1');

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
