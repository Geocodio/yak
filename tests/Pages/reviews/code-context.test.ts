import { mkdirSync } from 'node:fs';
import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

const shots = process.env.REVIEW_SHOTS;
const box = (page: Page) => page.getByTestId('review-finding-box');
const CONTROLLER = 'app/Http/Controllers/UsageExportController.php';

async function shot(page: Page, name: string): Promise<void> {
    if (shots !== undefined) {
        mkdirSync(shots, { recursive: true });
        await new Promise((resolve) => setTimeout(resolve, 450));
        await page.screenshot({ path: `${shots}/${name}.png` });
    }
}

test.describe('a finding in the code', () => {
    test('opens the Files panel at the finding, under its line, with its tabs', async ({ yak, page }) => {
        await yak.open('thread/reviews/code-context');

        await page.getByTestId('review-finding-open-1').click();

        await expect(page.getByTestId('files-view')).toHaveAttribute('data-mode', 'changed');
        await expect(box(page)).toBeVisible();
        await expect(box(page)).toHaveAttribute('data-finding-id', '1');
        await expect(box(page).getByTestId('finding-position')).toHaveText('Finding 1 of 4');
        await expect(box(page).getByTestId('finding-severity')).toHaveText('Must fix');
        await expect(box(page).getByTestId('finding-source')).toHaveText('· Yak');
        await expect(box(page).getByTestId('finding-proof-mark')).toHaveText('traced');
        await expect(box(page).getByTestId('finding-location')).toHaveText(`${CONTROLLER}:41`);
        await expect(box(page)).toContainText('Export loads every');
        await expect(page.getByTestId(`changes-file-findings-${CONTROLLER}`)).toHaveText('1 finding');
        await expect(page.getByTestId('changes-file-findings-routes/web.php')).toHaveText('1 finding');

        // The box sits inside the diff of that file, right under the line it points at.
        await expect(page.locator(`[data-file-key="${CONTROLLER}"]`).getByTestId('review-finding-box')).toBeVisible();

        // No Proof tab: no deep review candidate backs this finding. The body suggestion shows as a small diff.
        await expect(box(page).getByRole('tab')).toHaveText(['Proposed change', 'Discussion']);
        await expect(box(page).getByTestId('finding-change-diff')).toContainText('foreach ($query->lazy() as $row) {');
        await box(page).getByTestId('finding-tab-discussion').click();
        await expect(box(page).getByTestId('finding-discussion')).toContainText('Posted on GitHub as an inline comment');
        await expect(box(page).getByTestId('finding-github-link')).toHaveAttribute('href', 'https://github.com/acme/app/pull/214#discussion_r5101');
        await expect(box(page).getByRole('button', { name: /Fix|Address/ })).toHaveCount(0);
        await shot(page, 'finding-inline');
        await page.emulateMedia({ colorScheme: 'dark' });
        await shot(page, 'finding-inline-dark');
    });

    test('shows the proof of a deep review finding and the proposed change as a small diff', async ({ yak, page }) => {
        await yak.open('thread/reviews/code-context');

        await page.getByTestId('review-finding-open-2').click();

        await expect(box(page).getByTestId('finding-source')).toHaveText('· Deep review');
        await expect(box(page).getByTestId('finding-proof-mark')).toHaveText('reproduced');
        await expect(box(page).getByRole('tab')).toHaveText(['Proof', 'Proposed change', 'Discussion']);
        await expect(box(page).getByTestId('finding-proof')).toContainText('The route skips the team policy.');
        await expect(box(page).getByTestId('finding-proof')).toContainText('php artisan test --filter=Example');
        await expect(box(page).getByTestId('finding-proof')).toContainText('FAILED: expected 1, got 2');
        await expect(box(page).getByTestId('finding-proof')).toContainText('tests/Proof/ExportPolicyTest.php');

        await box(page).getByTestId('finding-tab-change').click();
        await expect(box(page).getByTestId('finding-change-diff')).toContainText("Route::get('/export', ExportController::class);");
        await expect(box(page).getByTestId('finding-change-diff')).toContainText("->can('view', 'team')");

        await box(page).getByTestId('finding-tab-discussion').click();
        await expect(box(page).getByTestId('finding-thread')).toContainText('priya-shah commented on this line');
        await expect(box(page).getByTestId('finding-thread')).toContainText('Can we gate this on the team policy?');
    });

    test('steps through the open findings with the arrows and wraps around', async ({ yak, page }) => {
        await yak.open('thread/reviews/code-context');
        await page.getByTestId('review-finding-open-1').click();

        await box(page).getByTestId('finding-next').click();
        await expect(box(page)).toHaveAttribute('data-finding-id', '2');
        await expect(box(page).getByTestId('finding-position')).toHaveText('Finding 2 of 4');
        await expect(page.locator('[data-file-key="routes/web.php"]').getByTestId('review-finding-box')).toBeVisible();
        // The finding it left shows as a small marker, which opens it again.
        await expect(page.locator('[data-testid="review-finding-marker"][data-finding-id="1"]')).toBeVisible();

        await box(page).getByTestId('finding-prev').click();
        await box(page).getByTestId('finding-prev').click();
        await expect(box(page).getByTestId('finding-position')).toHaveText('Finding 4 of 4');

        await box(page).getByTestId('finding-close').click();
        await expect(box(page)).toHaveCount(0);
        await page.getByTestId('review-finding-marker').first().click();
        await expect(box(page)).toBeVisible();
    });

    test('draws a finding whose line is outside the changed lines above the file diff, and one in a file the thread did not change with a note', async ({ yak, page }) => {
        await yak.open('thread/reviews/code-context');
        await page.getByTestId('review-finding-open-3').click();

        await expect(box(page).getByTestId('finding-position')).toHaveText('Finding 3 of 4');
        await expect(page.locator('[data-file-key="resources/js/pages/Usage/Index.tsx"]').getByTestId('review-finding-box')).toBeVisible();
        await expect(box(page).getByTestId('finding-note')).toHaveCount(0);

        await box(page).getByTestId('finding-next').click();

        await expect(box(page).getByTestId('finding-location')).toHaveText('app/Exports/UsageCsv.php:19');
        await expect(box(page).getByTestId('finding-note')).toHaveText("Not in this thread's changes: this is the file and line Yak reviewed.");
    });

    test('makes the path of a deep review finding a link too', async ({ yak, page }) => {
        await yak.open('thread/reviews/code-context');

        await page.getByTestId('deep-review-card').getByTestId('review-finding-open-2').click();

        await expect(box(page)).toHaveAttribute('data-finding-id', '2');
    });
});

test.describe('the commits since the review', () => {
    test('opens the range from the conversation line, with the header, the commits and the box of touched findings', async ({ yak, page }) => {
        await yak.open('thread/reviews/code-context');

        await page.getByTestId('review-commits-view').click();

        await expect(page.getByTestId('review-range-view')).toBeVisible();
        await expect(page.getByTestId('range-title')).toHaveText("Changes since Yak's review · a41c9e2 → 9f3c1d0 · +4 −2");
        await expect(page.getByTestId('range-commit')).toHaveCount(2);
        await expect(page.getByTestId('range-commit').first()).toContainText('c3d4e5f');
        await expect(page.getByTestId('range-commit').first()).toContainText('Stream the export instead of loading it');
        await expect(page.getByTestId('range-commit').first()).toContainText('jane · 1h ago');

        await expect(page.getByTestId('range-touches-title')).toHaveText('Touches 2 of 4 open findings');
        await expect(page.getByTestId('range-touch-1')).toContainText(`${CONTROLLER}:41`);
        await expect(page.getByTestId('range-touch-1')).toContainText('changed near this finding');
        await expect(page.getByTestId('range-touch-2')).toContainText('routes/web.php:212');
        await expect(page.getByTestId('range-touch-2')).toContainText('file changed, lines untouched');
        await expect(page.getByTestId('range-untouched')).toHaveText("2 other open findings are in files these commits don't touch.");
        await shot(page, 'range');
        await page.emulateMedia({ colorScheme: 'dark' });
        await shot(page, 'range-dark');
    });

    test('shows the diff of the range with the open findings marked on their lines', async ({ yak, page }) => {
        await yak.open('thread/reviews/code-context');
        await page.getByTestId('review-commits-view').click();

        const card = page.getByTestId('review-range-view').locator(`[data-file-key="${CONTROLLER}"]`);

        await expect(card.getByTestId('changes-diff-viewer')).toContainText('UsageDay::query()');
        await expect(card.getByTestId('review-finding-marker')).toHaveAttribute('data-finding-id', '1');
        await expect(page.getByTestId('review-range-view').getByTestId('changes-file-card')).toHaveCount(3);
    });

    test('opens a touched finding in the code and goes back to the changes of the thread', async ({ yak, page }) => {
        await yak.open('thread/reviews/code-context');
        await page.getByTestId('review-commits-view').click();

        await page.getByTestId('range-touch-1').click();

        await expect(page.getByTestId('review-range-view')).toHaveCount(0);
        await expect(box(page)).toHaveAttribute('data-finding-id', '1');

        await page.getByTestId('review-commits-view').click();
        await expect(page.getByTestId('review-range-view')).toBeVisible();
        await page.getByTestId('range-back').click();
        await expect(page.getByTestId('review-range-view')).toHaveCount(0);
        await expect(page.getByTestId('changes-summary')).toContainText('3 files changed');
    });

    test('opens from the stale review in the Overview', async ({ yak, page }) => {
        await yak.open('thread/reviews/code-context');

        await page.getByTestId('review-view-changes-214').click();

        await expect(page.getByTestId('review-range-view')).toBeVisible();
    });

    test('shows a skeleton while GitHub is read, then the range once the read has finished', async ({ yak, page }) => {
        const range = '/threads/thread01/reviews/214/range';
        let ready: unknown;
        await yak.open('thread/reviews/code-context', undefined, undefined, (opened) => {
            ready = opened.answers?.[range];
            opened.answers = { ...opened.answers, [range]: { state: 'loading', data: null, updatedAt: null, error: null } };
        });
        await page.getByTestId('review-commits-view').click();

        await expect(page.getByTestId('range-loading')).toBeVisible();

        yak.answers[range] = ready;
        await page.clock.fastForward(3000);

        await expect(page.getByTestId('range-commit')).toHaveCount(2);
        await expect(page.getByTestId('range-loading')).toHaveCount(0);
    });

    test('says GitHub could not be reached and offers a retry', async ({ yak, page }) => {
        await yak.open('thread/reviews/code-context', undefined, undefined, (opened) => {
            opened.answers = { ...opened.answers, '/threads/thread01/reviews/214/range': { state: 'unreachable', data: null, updatedAt: null, error: 'GitHub did not answer.' } };
        });
        await page.getByTestId('review-commits-view').click();

        await expect(page.getByTestId('range-unreachable')).toContainText('Could not load the commits from GitHub');
        await expect(page.getByTestId('range-unreachable').getByRole('button', { name: 'Retry' })).toBeVisible();
    });
});
