import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

/* What the server sends is checked in tests/Feature/Threads/ThreadReviews*Test.php, and the wording in reviewWords.test.mjs. Here: how the screens show it and what a click does. */
const reviews = (page: Page) => page.getByTestId('overview-reviews');

test.describe('the Reviews group of the Overview', () => {
    test('shows a running deep review: the tier, the counts, the progress, the teammates and the glyphs', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-running');
        const card = page.getByTestId('review-card-214');

        await expect(reviews(page)).toContainText('latest round');
        await expect(card).toContainText('Export usage as CSV');
        await expect(page.getByTestId('review-tier-214')).toContainText('Careful');
        await expect(page.getByTestId('review-yak-line-214')).toContainText('Changes needed');
        await expect(page.getByTestId('review-counts-214').getByLabel('2 must fix')).toBeVisible();
        await expect(page.getByTestId('review-counts-214').getByLabel('1 should fix')).toBeVisible();
        await expect(page.getByTestId('review-counts-214').getByLabel('2 nits')).toBeVisible();
        await expect(page.getByTestId('review-deep-214')).toContainText('2/6');
        await expect(page.getByTestId('review-deep-214').getByRole('progressbar')).toHaveAttribute('aria-valuenow', '2');
        await expect(page.getByTestId('review-teammate-priya-shah')).toContainText('changes requested');
        await expect(page.getByTestId('review-teammate-priya-shah').getByLabel('1 open thread')).toBeVisible();
        await expect(page.getByTestId('review-teammate-sam-lee').getByLabel('Waiting for a review')).toBeVisible();

        for (const glyph of [page.getByTestId('thread-header-pr-review'), page.getByTestId('thread-review-glyph-thread01')]) {
            await expect(glyph).toHaveAttribute('data-tone', 'fail');
            await expect(glyph).toHaveAttribute('data-activity', 'running');
            await expect(glyph).toHaveAccessibleName('Yak review: 2 to fix, Yak is reviewing');
        }
    });

    test('waits for the reset of the usage limit to offer a retry, and says in the conversation why the review stopped', async ({ yak, page }) => {
        await yak.open('thread/reviews/failed-usage-limit');

        await expect(page.getByTestId('review-failure-214')).toContainText('Shared account at its limit · resets 11:30 AM');
        await expect(page.getByTestId('review-retry-214')).toBeDisabled();
        await expect(page.getByTestId('review-retry-214')).toHaveText('Retry after 11:30 AM');
        await expect(page.getByTestId('review-run-log-214')).toHaveCount(0);
        await expect(page.getByTestId('thread-header-pr-review')).toHaveAttribute('data-activity', 'limit');
        await expect(page.getByTestId('review-stopped-line')).toContainText("Yak's review of #214 stopped");

        await page.clock.fastForward('02:05:00');
        await expect(page.getByTestId('review-retry-214')).toHaveText('Retry review');
        yak.answer('POST', '/threads/thread01/request-review', { status: 302, headers: { location: '/threads/thread01' } });
        await page.getByTestId('review-retry-214').click();
        await yak.waitForSent('POST', '/threads/thread01/request-review');
    });

    test('offers the run log and a retry at once for another kind of failure', async ({ yak, page }) => {
        await yak.open('thread/reviews/failed-usage-limit', (props) => {
            const failure = { kind: 'timeout', resetsAt: null, message: 'The run timed out.' } as const;
            Object.assign(props.reviews.pullRequests[0], { failure, glyph: null });
            Object.assign(props.reviews.events[0], { failure });
        });

        await expect(page.getByTestId('review-failure-214')).toContainText('The review run timed out');
        await expect(page.getByTestId('review-run-log-214')).toHaveAttribute('href', '/pr-reviews/for/acme/app/214');
        await expect(page.getByTestId('review-retry-214')).toBeEnabled();
    });

    test('says the deep review did not finish, and that the fast review stands', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-failed');

        await expect(page.getByTestId('review-yak-line-214')).toContainText("Deep review didn't finish");
        await expect(page.getByTestId('thread-header-pr-review')).toHaveAttribute('data-activity', 'limit');
        await expect(page.getByTestId('review-stopped-line')).toContainText('The fast review stands.');
    });

    test('shows one line for each pull request when there are three', async ({ yak, page }) => {
        await yak.open('thread/reviews/several');

        await expect(page.getByTestId('reviews-collapsed').getByRole('listitem')).toHaveCount(3);
        await expect(page.getByTestId('review-line-214')).toContainText('Reviewed');
        await expect(page.getByTestId('review-line-41')).toContainText('Not reviewed');
        await expect(page.getByTestId('review-line-77')).toContainText('Reviewing');
        await expect(page.getByTestId('review-card-214')).toHaveCount(0);
        await expect(page.getByTestId('thread-header-pull-requests-review')).toHaveAttribute('data-activity', 'running');
    });

    test('shows skeleton rows until the reviews arrive', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card', (props) => {
            delete (props as { reviews?: unknown }).reviews;
        });

        await expect(page.getByTestId('reviews-loading')).toBeVisible();
    });

    test('says reviews start when Yak opens a pull request, while one is opening', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card', (props) => {
            props.reviews = { pullRequests: [], events: [] };
            props.thread.pullRequestOpening = { state: 'opening', error: null, at: null };
        });

        await expect(page.getByTestId('reviews-empty')).toHaveText('Reviews start when Yak opens a pull request.');
    });

    test('says reviews are off, with a link to the settings', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card', (props) => {
            Object.assign(props.reviews.pullRequests[0], { state: 'off', settingsUrl: '/repos/acme/app/settings/review', round: 0, glyph: null, tier: null });
        });

        await expect(page.getByTestId('review-yak-line-214')).toContainText('Reviews off');
        await expect(page.getByTestId('review-settings-214')).toHaveAttribute('href', '/repos/acme/app/settings/review');
    });
});

test.describe('the review result in the conversation', () => {
    test('shows the verdict and the most severe findings, opens the rest and the notes, and rates a finding', async ({ yak, page }) => {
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
        await expect(card.getByRole('button', { name: /Address/ })).toHaveCount(0);

        const more = card.getByRole('button', { name: '2 more findings' });
        await expect(more).toHaveAttribute('aria-expanded', 'false');
        await more.click();
        await expect(card.getByRole('listitem')).toHaveCount(5);
        await expect(card.getByRole('button', { name: 'Fewer findings' })).toHaveAttribute('aria-expanded', 'true');

        await expect(card.getByTestId('review-notes')).toHaveCount(0);
        await card.getByTestId('review-notes-toggle').click();
        await expect(card.getByTestId('review-notes')).toContainText('Check the route policy first.');
        await expect(card.getByTestId('review-github-link')).toHaveAttribute('href', 'https://github.com/acme/app/pull/214#pullrequestreview-4401');

        await page.getByTestId('finding-rating-up-1').hover();
        await expect(page.getByRole('tooltip')).toContainText('Saved in Yak only: link GitHub to post it there');
        await page.getByTestId('finding-rating-up-1').click();
        expect((await yak.waitForSent('POST', '/review-findings/1/rating')).body).toMatchObject({ value: 'up' });

        await page.getByTestId('finding-rating-down-2').click();
        await expect(page.getByTestId('finding-rating-reasons-2')).toContainText('Noise / nitpick');
        await page.getByTestId('finding-rating-note-2').fill('Already in the style guide');
        await page.getByTestId('finding-rating-reason-noise').click();
        expect((await yak.waitForSent('POST', '/review-findings/2/rating')).body).toMatchObject({ value: 'down', reason: 'noise', note: 'Already in the style guide' });
        await expect(page.getByTestId('finding-rating-reasons-2')).toHaveCount(0);
    });

    test('keeps a rating and offers a retry when GitHub did not take the reaction', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card', (props) => {
            Object.assign(props.reviews.events[0].findings[0], { rating: { value: 'down', reason: 'wrong', note: null, github: 'failed', postsToGitHub: true } });
        });
        const failed = page.getByTestId('finding-rating-failed-1');

        await expect(page.getByTestId('finding-rating-1')).toHaveAttribute('data-value', 'down');
        await expect(failed).toContainText("GitHub didn't take it");
        await failed.getByRole('button', { name: 'Retry' }).click();

        expect((await yak.waitForSent('POST', '/review-findings/1/rating')).body).toMatchObject({ value: 'down', reason: 'wrong' });
    });

    test('stamps a review with nothing to fix LGTM, with the mascot on the corner of the card', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card', (props) => {
            Object.assign(props.reviews.events[0], { verdict: 'Looks good', verdictTone: 'ok', totalFindings: 0, findings: [] });
        });
        const clean = page.getByTestId('review-result-card').getByTestId('review-result-clean');

        await expect(clean.getByTestId('review-result-verdict')).toHaveText('· Looks good');
        await expect(clean).toContainText('Nothing to fix · fast review · a41c9e2');
        await expect(clean.getByTestId('review-lgtm-stamp')).toHaveText(/Yak.*LGTM/);
        await expect(clean.locator('img[src="/mascot-lgtm.webp"]')).toBeVisible();
    });

    test('says every finding is settled, without the mascot, when the findings were all addressed', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card', (props) => {
            Object.assign(props.reviews.events[0], { totalFindings: 3, findings: [] });
        });
        const clean = page.getByTestId('review-result-card').getByTestId('review-result-clean');

        await expect(clean).toHaveText('Every finding has been settled.');
        await expect(clean.locator('img')).toHaveCount(0);
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('shows the Reviews group and the review result inside the screen', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-running');

        await page.getByTestId('thread-phone-tab-overview').click();
        await expect(page.getByTestId('review-card-214')).toContainText('Careful');
        const box = await page.getByTestId('review-card-214').boundingBox();
        expect((box?.x ?? 0) + (box?.width ?? 0)).toBeLessThanOrEqual(375);

        await page.getByTestId('thread-phone-tab-chat').click();
        await expect(page.getByTestId('review-result-card')).toBeVisible();
        const card = await page.getByTestId('review-result-card').boundingBox();
        expect((card?.x ?? 0) + (card?.width ?? 0)).toBeLessThanOrEqual(375);
    });
});
