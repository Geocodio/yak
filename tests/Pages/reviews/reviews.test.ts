import { mkdirSync } from 'node:fs';
import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

const shots = process.env.REVIEW_SHOTS;
const reviews = (page: Page) => page.getByTestId('overview-reviews');

async function shot(page: Page, name: string): Promise<void> {
    if (shots !== undefined) {
        mkdirSync(shots, { recursive: true });
        await new Promise((resolve) => setTimeout(resolve, 450));
        await page.screenshot({ path: `${shots}/${name}.png` });
    }
}

test.describe('the Reviews group of the Overview', () => {
    test('shows a running deep review: the tier, the counts, the progress and the teammates', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-running');
        const card = page.getByTestId('review-card-214');

        await expect(reviews(page)).toContainText('Reviews');
        await expect(reviews(page)).toContainText('latest round');
        await expect(card).toContainText('#214');
        await expect(card).toContainText('Export usage as CSV');
        await expect(page.getByTestId('review-tier-214')).toContainText('Careful');
        await expect(page.getByTestId('review-yak-line-214')).toContainText('Changes needed');
        await expect(page.getByTestId('review-counts-214').getByLabel('2 must fix')).toBeVisible();
        await expect(page.getByTestId('review-counts-214').getByLabel('1 should fix')).toBeVisible();
        await expect(page.getByTestId('review-counts-214').getByLabel('2 nits')).toBeVisible();
        await expect(page.getByTestId('review-deep-214')).toContainText('Deep review');
        await expect(page.getByTestId('review-deep-214')).toContainText('2/6');
        await expect(page.getByTestId('review-deep-214').getByRole('progressbar')).toHaveAttribute('aria-valuenow', '2');
        await expect(page.getByTestId('review-teammate-priya-shah')).toContainText('changes requested');
        await expect(page.getByTestId('review-teammate-priya-shah').getByLabel('1 open thread')).toBeVisible();
        await expect(page.getByTestId('review-teammate-sam-lee')).toContainText('review requested');
        await expect(page.getByTestId('review-teammate-sam-lee').getByLabel('Waiting for a review')).toBeVisible();
        await shot(page, 'deep-running');
        await page.emulateMedia({ colorScheme: 'dark' });
        await shot(page, 'deep-running-dark');
    });

    test('puts the glyph on the header button: the must-fix count and a spinner', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-running');
        const glyph = page.getByTestId('thread-header-pr-review');

        await expect(glyph).toHaveAttribute('data-tone', 'fail');
        await expect(glyph).toHaveAttribute('data-activity', 'running');
        await expect(glyph).toHaveAccessibleName('Yak review: 2 to fix, Yak is reviewing');
        await expect(glyph).toContainText('2');
    });

    test('keeps the Yak review out of the checks of the pull request', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-running');

        await expect(page.getByTestId('overview')).not.toContainText('Yak review check');
    });

    test('says why a review stopped on the usage limit and waits for the reset to offer a retry', async ({ yak, page }) => {
        await yak.open('thread/reviews/failed-usage-limit');
        const failure = page.getByTestId('review-failure-214');

        await expect(page.getByTestId('review-card-214')).toContainText('Stopped');
        await expect(failure).toContainText('Shared account at its limit · resets 11:30 AM');
        await expect(page.getByTestId('review-retry-214')).toBeDisabled();
        await expect(page.getByTestId('review-retry-214')).toHaveText('Retry after 11:30 AM');
        await expect(page.getByTestId('review-run-log-214')).toHaveCount(0);
        await expect(page.getByTestId('thread-header-pr-review')).toHaveAttribute('data-activity', 'limit');
        await shot(page, 'failed-usage-limit');

        await page.clock.fastForward('02:05:00');
        await expect(page.getByTestId('review-retry-214')).toBeEnabled();
        await expect(page.getByTestId('review-retry-214')).toHaveText('Retry review');
        yak.answer('POST', '/threads/thread01/request-review', { status: 302, headers: { location: '/threads/thread01' } });
        await page.getByTestId('review-retry-214').click();
        await yak.waitForSent('POST', '/threads/thread01/request-review');
    });

    test('shows the message, the run log and a retry for another kind of failure', async ({ yak, page }) => {
        await yak.open('thread/reviews/failed-timeout');

        await expect(page.getByTestId('review-failure-214')).toContainText('The review run timed out');
        await expect(page.getByTestId('review-run-log-214')).toHaveAttribute('href', '/pr-reviews/for/acme/app/214');
        await expect(page.getByTestId('review-retry-214')).toBeEnabled();
    });

    test('says a review is out of date, with the commit it saw and a way to review again', async ({ yak, page }) => {
        await yak.open('thread/reviews/stale');

        await expect(page.getByTestId('review-yak-line-214')).toContainText('reviewed a41c9e2');
        await expect(page.getByTestId('review-stale-214')).toContainText('New commits since this review');
        await expect(page.getByTestId('review-tier-214')).toContainText('Quick');
        await expect(page.getByTestId('review-retry-214')).toHaveText('Re-review');
        await shot(page, 'stale');
    });

    test('says the deep review did not finish, and that the fast review stands', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-failed');

        await expect(page.getByTestId('review-yak-line-214')).toContainText("Deep review didn't finish");
        await expect(page.getByTestId('thread-header-pr-review')).toHaveAttribute('data-activity', 'limit');
    });

    test('shows one line for each pull request when there are three', async ({ yak, page }) => {
        await yak.open('thread/reviews/several');

        await expect(page.getByTestId('reviews-collapsed').getByRole('listitem')).toHaveCount(3);
        await expect(page.getByTestId('review-line-214')).toContainText('Reviewed');
        await expect(page.getByTestId('review-line-41')).toContainText('Not reviewed');
        await expect(page.getByTestId('review-line-77')).toContainText('Reviewing');
        await expect(page.getByTestId('review-card-214')).toHaveCount(0);
        await expect(page.getByTestId('thread-header-pull-requests-review')).toHaveAttribute('data-activity', 'running');
        await shot(page, 'several');
    });

    test('shows skeleton rows until the reviews arrive, and says nothing before a pull request', async ({ yak, page }) => {
        await yak.open('thread/reviews/stale', (props) => {
            delete (props as { reviews?: unknown }).reviews;
        });
        await expect(page.getByTestId('reviews-loading')).toBeVisible();
    });

    test('says reviews start when Yak opens a pull request, while one is opening', async ({ yak, page }) => {
        await yak.open('thread/reviews/stale', (props) => {
            props.reviews = { pullRequests: [], events: [] };
            props.thread.pullRequestOpening = { state: 'opening', error: null, at: null };
        });

        await expect(page.getByTestId('reviews-empty')).toHaveText('Reviews start when Yak opens a pull request.');
    });

    test('is not there when the thread has no pull request', async ({ yak, page }) => {
        await yak.open('thread/reviews/stale', (props) => {
            props.reviews = { pullRequests: [], events: [] };
        });

        await expect(reviews(page)).toHaveCount(0);
    });

    test('says reviews are off, with a link to the settings, or why a pull request was skipped', async ({ yak, page }) => {
        await yak.open('thread/reviews/stale', (props) => {
            Object.assign(props.reviews.pullRequests[0], { state: 'off', settingsUrl: '/repos/acme/app/settings/review', round: 0, glyph: null, tier: null });
        });
        await expect(page.getByTestId('review-yak-line-214')).toContainText('Reviews off');
        await expect(page.getByTestId('review-settings-214')).toHaveAttribute('href', '/repos/acme/app/settings/review');

        await yak.open('thread/reviews/stale', (props) => {
            Object.assign(props.reviews.pullRequests[0], { state: 'skipped', skip: { code: 'draft', reason: 'draft PR' }, round: 0, glyph: null, tier: null });
        });
        await expect(page.getByTestId('review-yak-line-214')).toContainText('Skipped: draft');
    });
});

test.describe('the review entries of the conversation', () => {
    test('shows the review result: the verdict, the most severe findings, and what is behind them', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card');
        const card = page.getByTestId('review-result-card');

        await expect(card).toContainText('Yak reviewed #214');
        await expect(card.getByTestId('review-result-verdict')).toContainText('Changes needed');
        await expect(card.getByTestId('review-result-verdict')).toHaveClass(/text-fail/);
        await expect(card).toContainText('fast review · a41c9e2');
        await expect(card.getByRole('listitem')).toHaveCount(3);
        await expect(card.getByRole('listitem').first()).toContainText('app/Http/Controllers/UsageExportController.php:41');
        await expect(card.getByRole('listitem').first().locator('code')).toHaveText('usage_days');
        await expect(card.getByRole('listitem').first()).toContainText('reproduced');
        await expect(card.getByRole('listitem').nth(1)).toContainText('traced');
        await expect(card.getByRole('button', { name: /Address/ })).toHaveCount(0);
        await expect(card).not.toContainText('Careful');

        await expect(card.getByTestId('review-notes')).toHaveCount(0);
        await card.getByTestId('review-notes-toggle').click();
        await expect(card.getByTestId('review-notes')).toContainText('Check the route policy first.');
        await expect(card.getByTestId('review-github-link')).toHaveAttribute('href', 'https://github.com/acme/app/pull/214#pullrequestreview-4401');
        await shot(page, 'result-card');
        await page.emulateMedia({ colorScheme: 'dark' });
        await shot(page, 'result-card-dark');
    });

    test('stamps a review with nothing to fix LGTM, with the mascot on the corner of the card', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card', (props) => {
            Object.assign(props.reviews.events[0], { verdict: 'Looks good', verdictTone: 'ok', totalFindings: 0, findings: [] });
        });
        const card = page.getByTestId('review-result-card');
        const clean = card.getByTestId('review-result-clean');

        await expect(clean).toContainText('Yak reviewed #214');
        await expect(clean.getByTestId('review-result-verdict')).toHaveText('· Looks good');
        await expect(clean).toContainText('Nothing to fix · fast review · a41c9e2');
        await expect(clean.getByTestId('review-lgtm-stamp')).toContainText('LGTM');
        await expect(clean.getByTestId('review-lgtm-stamp')).toContainText('Yak');
        await expect(clean.locator('img[src="/mascot-lgtm.webp"]')).toBeVisible();
        await expect(card.getByRole('listitem')).toHaveCount(0);
        await shot(page, 'result-card-lgtm');
        await page.emulateMedia({ colorScheme: 'dark' });
        await shot(page, 'result-card-lgtm-dark');
    });

    test('says approved on the stamp only when Yak approved on GitHub', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card', (props) => {
            Object.assign(props.reviews.events[0], { verdict: 'Approved', verdictTone: 'ok', totalFindings: 0, findings: [] });
        });

        await expect(page.getByTestId('review-lgtm-stamp')).toContainText('Approved');
        await expect(page.getByTestId('review-result-verdict')).toHaveText('· Approved');
    });

    test('says every finding is settled, without the mascot, when the findings were all addressed', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card', (props) => {
            Object.assign(props.reviews.events[0], { totalFindings: 3, findings: [] });
        });
        const clean = page.getByTestId('review-result-card').getByTestId('review-result-clean');

        await expect(clean).toHaveText('Every finding has been settled.');
        await expect(clean.locator('img')).toHaveCount(0);
    });

    test('opens the findings that did not fit in place', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card');
        const card = page.getByTestId('review-result-card');
        const more = card.getByRole('button', { name: '2 more findings' });

        await expect(more).toHaveAttribute('aria-expanded', 'false');
        await more.click();
        await expect(card.getByRole('listitem')).toHaveCount(5);
        await expect(card.getByRole('button', { name: 'Fewer findings' })).toHaveAttribute('aria-expanded', 'true');
    });

    test('says what the deep review added and withdrew, and that commits came after it', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-finished');

        await expect(page.getByTestId('deep-review-card')).toContainText('Deep review finished on #214');
        await expect(page.getByTestId('deep-review-card')).toContainText('added 1 finding, withdrew 1 finding');
        await expect(page.getByTestId('deep-review-card').getByRole('listitem')).toHaveCount(1);
        await expect(page.getByTestId('review-commits-line')).toContainText("New commits were pushed to #214 after Yak's review.");
        await expect(page.getByTestId('review-commits-line').getByRole('button')).toHaveText('View changes');
    });

    test('says in one muted line that a review stopped, and why', async ({ yak, page }) => {
        await yak.open('thread/reviews/failed-usage-limit');
        await expect(page.getByTestId('review-stopped-line')).toContainText("Yak's review of #214 stopped: the shared Claude account hit its 5-hour limit. Yak won't retry on its own.");
        await shot(page, 'stopped-line');

        await yak.open('thread/reviews/failed-timeout');
        await expect(page.getByTestId('review-stopped-line')).toContainText("Yak's review of #214 failed: the run timed out.");

        await yak.open('thread/reviews/deep-failed');
        await expect(page.getByTestId('review-stopped-line')).toContainText("The deep review of #214 didn't finish");
        await expect(page.getByTestId('review-stopped-line')).toContainText('The fast review stands.');
    });
});

test.describe('the thread list', () => {
    test('shows the review glyph next to the pull request of a row', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-running');
        const glyph = page.getByTestId('thread-review-glyph-thread01');

        await expect(page.getByTestId('thread-pull-requests-thread01')).toContainText('#214');
        await expect(glyph).toHaveAttribute('data-tone', 'fail');
        await expect(glyph).toHaveAttribute('data-activity', 'running');
        await expect(glyph).toHaveAccessibleName('Yak review: 2 to fix, Yak is reviewing');
    });

    test('shows no glyph for a pull request without a review', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-running', (props) => {
            for (const row of props.threadList!.threads) {
                row.pullRequests.forEach((pullRequest: { review?: unknown }) => (pullRequest.review = null));
            }
        });

        await expect(page.getByTestId('thread-pull-requests-thread01')).toBeVisible();
        await expect(page.getByTestId('thread-review-glyph-thread01')).toHaveCount(0);
    });
});

test.describe('rating a finding', () => {
    test('sends a thumbs up for the finding and says when it stays in Yak', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card');
        const rating = page.getByTestId('finding-rating-1');

        await rating.getByTestId('finding-rating-up-1').hover();
        await expect(page.getByRole('tooltip')).toContainText('Saved in Yak only: link GitHub to post it there');
        await rating.getByTestId('finding-rating-up-1').click();

        expect((await yak.waitForSent('POST', '/review-findings/1/rating')).body).toMatchObject({ value: 'up' });
    });

    test('asks for a reason on a thumbs down and sends the one that was tapped', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card');

        await page.getByTestId('finding-rating-down-2').click();
        await expect(page.getByTestId('finding-rating-reasons-2')).toContainText('Noise / nitpick');
        await page.getByTestId('finding-rating-note-2').fill('Already in the style guide');
        await page.getByTestId('finding-rating-reason-noise').click();

        expect((await yak.waitForSent('POST', '/review-findings/2/rating')).body).toMatchObject({ value: 'down', reason: 'noise', note: 'Already in the style guide' });
        await expect(page.getByTestId('finding-rating-reasons-2')).toHaveCount(0);
    });

    test('keeps the rating and offers a retry when GitHub did not take the reaction', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card', (props) => {
            Object.assign(props.reviews.events[0].findings[0], { rating: { value: 'down', reason: 'wrong', note: null, github: 'failed', postsToGitHub: true } });
        });
        const failed = page.getByTestId('finding-rating-failed-1');

        await expect(page.getByTestId('finding-rating-1')).toHaveAttribute('data-value', 'down');
        await expect(failed).toContainText("GitHub didn't take it");
        await failed.getByRole('button', { name: 'Retry' }).click();

        expect((await yak.waitForSent('POST', '/review-findings/1/rating')).body).toMatchObject({ value: 'down', reason: 'wrong' });
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('shows the Reviews group and the review result inside the screen', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-running');

        await page.getByTestId('thread-phone-tab-overview').click();
        await expect(page.getByTestId('review-card-214')).toBeVisible();
        await expect(page.getByTestId('review-card-214')).toContainText('Careful');
        await shot(page, 'phone-reviews');
        const box = await page.getByTestId('review-card-214').boundingBox();
        expect((box?.x ?? 0) + (box?.width ?? 0)).toBeLessThanOrEqual(375);

        await page.getByTestId('thread-phone-tab-chat').click();
        await expect(page.getByTestId('review-result-card')).toBeVisible();
        await shot(page, 'phone-result');
        const card = await page.getByTestId('review-result-card').boundingBox();
        expect((card?.x ?? 0) + (card?.width ?? 0)).toBeLessThanOrEqual(375);
    });
});
