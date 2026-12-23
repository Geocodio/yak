import type { ReviewStatus } from '@/threads/reviewStatus';
import type { ThreadReviews } from '@/types/reviews';
import { expect, test } from '../support/yak.ts';

const failing = (blockers: ReviewStatus['blockers']) => ({ reviews }: { reviews: ThreadReviews }): void => {
    for (const holder of [...reviews.pullRequests, ...(reviews.tabs ?? [])]) {
        (holder as { status: ReviewStatus }).status = { ...(holder as { status: ReviewStatus }).status, key: 'reviewed', tone: 'you', blockers };
    }
};
const check = (name: string, job: number): ReviewStatus['blockers'][number] => ({ kind: 'checks', name, url: `https://github.com/acme/app/actions/runs/1/job/${job}` });

test('the bar and the Review tab name the failed checks, each with a link to its page on GitHub', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewed', failing([check('Tests (1/2)', 1), check('Tests (2/2)', 2), check('PHPStan', 3), check('Lint', 4), check('Docs', 5)]));
    const detail = page.getByTestId('review-bar-detail');

    await expect(page.getByTestId('review-bar-title')).toHaveText('Checks failed');
    await expect(detail).toHaveText('Tests (1/2), Tests (2/2), PHPStan and 2 more');
    await expect(detail.getByRole('link', { name: 'PHPStan' })).toHaveAttribute('href', 'https://github.com/acme/app/actions/runs/1/job/3');
    await expect(detail.getByRole('link', { name: '2 more' })).toHaveAttribute('href', 'https://github.com/acme/app/pull/214/checks');

    // Only the hash differs, so without this the browser keeps the first page and its data.
    await page.goto('about:blank');
    await yak.open('thread/reviews/state-reviewed', failing([check('Lint', 4)]), '/threads/thread01#panel=review');
    await expect(page.getByTestId('review-status-detail')).toHaveText('Lint');
});

test('the bar says only that checks failed when nobody knows which', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewed', failing([{ kind: 'checks', name: null }]));

    await expect(page.getByTestId('review-bar-title')).toHaveText('Checks failed');
    await expect(page.getByTestId('review-bar-detail')).toHaveCount(0);
});
