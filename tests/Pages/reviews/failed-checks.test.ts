import type { KnownCiFix, ReviewStatus } from '@/threads/reviewStatus';
import type { ThreadReviews } from '@/types/reviews';
import { expect, test } from '../support/yak.ts';

const failing = (blockers: ReviewStatus['blockers']) => ({ reviews }: { reviews: ThreadReviews }): void => {
    for (const holder of [...reviews.pullRequests, ...(reviews.tabs ?? [])]) {
        (holder as { status: ReviewStatus }).status = { ...(holder as { status: ReviewStatus }).status, key: 'reviewed', tone: 'you', blockers };
    }
    // The server lets a failed check lead over a person who was asked.
    for (const tab of reviews.tabs ?? []) {
        tab.feedback!.headline.kind = 'status';
    }
};
const check = (name: string, job: number, fix?: KnownCiFix): ReviewStatus['blockers'][number] => ({ kind: 'checks', name, url: `https://github.com/acme/app/actions/runs/1/job/${job}`, ...(fix === undefined ? {} : { fix }) });
const openFix: KnownCiFix = { state: 'open', number: 9, url: 'https://github.com/acme/app/pull/9', isAwaited: true };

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

test('a check that Yak already fixes elsewhere points to that fix, and can still be fixed here', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewed', (props) => {
        failing([check('Security Audit', 1, openFix)])(props);
        props.reviews.pullRequests[0].canAskToFix = true;
    });

    await expect(page.getByTestId('review-bar-title')).toHaveText('Already fixed in #9');
    await expect(page.getByTestId('review-bar-detail')).toHaveText('Security Audit fails on other branches too. Yak updates this branch when the fix merges.');
    await expect(page.getByTestId('review-bar-action')).toHaveText('Open #9');
    await expect(page.getByTestId('review-bar-fix-anyway')).toHaveText('Fix here anyway');
});

test('a fix in a thread that the person cannot open is named without a link', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewed', (props) => {
        failing([check('Security Audit', 1, { state: 'working', number: null, url: null, isAwaited: true })])(props);
        props.reviews.pullRequests[0].canAskToFix = true;
    });

    await expect(page.getByTestId('review-bar-title')).toHaveText('Yak is fixing this in another thread');
    await expect(page.getByTestId('review-bar-action')).toHaveText('Fix here anyway');
    await expect(page.getByTestId('review-bar-fix-anyway')).toHaveCount(0);
});

test('with one check covered the bar offers to fix the rest', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewed', (props) => {
        failing([check('Security Audit', 1, openFix), check('Tests', 2)])(props);
        props.reviews.pullRequests[0].canAskToFix = true;
    });

    await expect(page.getByTestId('review-bar-title')).toHaveText('Checks failed');
    await expect(page.getByTestId('review-bar-detail')).toContainText('Security Audit is already fixed in #9');
    await expect(page.getByTestId('review-bar-action')).toHaveText('Ask Yak to fix the rest');
});

test('nothing is asked of a person while Yak updates the branch with the merged fix', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewed', (props) => {
        failing([check('Security Audit', 1, { ...openFix, state: 'merged' })])(props);
        props.reviews.pullRequests[0].canAskToFix = true;
    });

    await expect(page.getByTestId('review-bar-title')).toHaveText('Updating this branch');
    await expect(page.getByTestId('review-bar-detail')).toHaveText('#9 merged, so the checks run again with the fix');
    await expect(page.getByTestId('review-bar-action')).toHaveCount(0);
});
