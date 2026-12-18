import type { ReviewTab, ThreadReviews } from '@/types/reviews';
import { expect, test } from '../support/yak.ts';

/* The states, counts and wording are checked in reviewTab.test.mjs, what the server sends in tests/Feature/Threads/Reviews/ReviewTabDataTest.php. Here: what the screens show and what a click or a key does. */

function tabOf(props: { reviews: ThreadReviews }): ReviewTab {
    const tab = props.reviews.tabs?.[0];

    if (tab === undefined) {
        throw new Error('The saved page has no Review tab.');
    }

    return tab;
}

test.describe('the review bar and the Review tab', () => {
    test('lead with the two decisions, answer one with a note from the bar, and fix a nit Yak left anyway from the tab', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running');
        const bar = page.getByTestId('review-bar');

        await expect(bar.getByTestId('review-bar-status')).toContainText('2 decisions need you. Yak is handling the other 5.');
        await bar.getByTestId('review-bar-primary').click();
        await expect(bar.getByTestId('bar-decision-card')).toHaveAttribute('data-step', 's1');
        await expect(bar.getByTestId('bar-decision-context')).toContainText('Every export downloads as usage.csv.');
        await expect(bar.getByTestId('bar-option-s1-0')).toContainText('acme-usage-2026-11.csv');
        await expect(bar.getByTestId('bar-decision-recommendation')).toHaveText('Yak recommends “Team and date range”. It keeps months apart.');

        await bar.getByTestId('bar-option-s1-1').click();
        expect((await yak.waitForSent('PUT', '/threads/thread01/review-questions/1/draft')).body).toEqual({ step: 's1', choices: ['Team only'], other: null });
        await bar.getByTestId('bar-decision-note').fill('Finance also wants the month in the sheet name.');
        await bar.getByTestId('bar-next-decision').click();
        expect((await yak.waitForSent('PUT', '/threads/thread01/review-questions/1/draft', 2)).body).toEqual({ step: 's1', choices: ['Team only'], other: 'Finance also wants the month in the sheet name.' });
        await expect(bar.getByTestId('bar-decision-card')).toHaveAttribute('data-step', 's2');

        await bar.getByTestId('review-bar-collapse').click();
        await bar.getByTestId('review-bar-open-review').click();
        const tab = page.getByTestId('review-tab');
        await expect(tab.getByTestId('review-headline-title')).toHaveText('2 decisions need you');
        await expect(tab.getByTestId('review-item-finding:2')).toHaveAttribute('aria-current', 'true');
        await expect(tab.getByTestId('tab-decision-card')).toHaveAttribute('data-step', 's1');
        await expect(tab.getByTestId('tab-option-s1-1')).toHaveAttribute('aria-checked', 'true');
        await expect(tab.getByTestId('tab-decision-note')).toHaveValue('Finance also wants the month in the sheet name.');
        await expect(page.getByTestId('thread-dock-count-review')).toHaveText('2');

        // j and k move through the list; the folded group opens on an item Yak handles.
        await page.locator('body').press('j');
        await expect(tab.getByTestId('review-item-finding:5')).toHaveAttribute('aria-current', 'true');
        await expect(tab.getByTestId('review-yak-list')).toHaveCount(0);
        await tab.getByTestId('review-yak-group').click();
        await tab.getByTestId('review-item-finding:4').click();
        await expect(tab.getByTestId('review-detail-left')).toContainText('Yak left this as is');
        await tab.getByTestId('review-fix-anyway').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/messages')).body.message).toBe('Fix finding:4 (app/Exports/UsageCsv.php:30) anyway: Use the shared header list.');

        // A teammate's reply waits for one click.
        await tab.getByTestId('review-item-thread:1').click();
        await tab.getByTestId('review-reply-post-6').click();
        await yak.waitForSent('POST', '/threads/thread01/review-items/6/reply');
    });

    test('sends every answer once each decision has one', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running', (props) => {
            for (const step of props.reviews.address?.questions?.steps ?? []) {
                step.draft = { choices: [step.options[0].label], other: null };
            }
        });

        await page.getByTestId('review-bar-primary').click();
        await page.getByTestId('bar-send-answers').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/review-questions/1/send')).body.version).toBe(2);
    });

    test('resumes a held deep review from the Review tab, and offers Retry when that fails', async ({ yak, page }) => {
        const held = (props: { reviews: ThreadReviews }) => {
            const tab = tabOf(props);
            tab.items = tab.items.map((item) => ({ ...item, state: 'confirmed', stepId: null }));
            Object.assign(props.reviews.pullRequests[0], { state: 'deep_held', canResumeDeep: true, deep: { state: 'held', heldUntil: '2026-12-19T01:00:00+00:00', percent: 91, done: null, total: null } });
            if (props.reviews.address !== undefined) {
                props.reviews.address.questions = null;
            }
        };

        await yak.open('thread/reviews/address-running', held);
        await page.getByTestId('review-bar-open-review').click();
        const tab = page.getByTestId('review-tab');
        await expect(tab.getByTestId('review-headline-title')).toHaveText('Deep review held at 91%');
        await tab.getByTestId('review-resume-deep').hover();
        await expect(page.getByTestId('rich-tooltip')).toHaveText('Starts now, using more of the shared account');
        await tab.getByTestId('review-resume-deep').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/reviews/214/resume-deep')).body.repo).toBe('acme/app');

        await yak.open('thread/reviews/address-running', (props) => {
            held(props);
            props.reviews.pullRequests[0].resumeDeep = { id: 9, kind: 'resume-deep:acme/app#214', status: 'failed', message: 'The deep review is no longer held.', result: null, startedAt: '2026-12-18T23:00:00+00:00', finishedAt: '2026-12-18T23:00:05+00:00' };
        });
        await page.getByTestId('review-bar-open-review').click();
        await expect(page.getByTestId('review-tab')).toContainText('The deep review is no longer held.');
        await page.getByTestId('job-failure').getByRole('button', { name: 'Retry' }).click();
        await yak.waitForSent('POST', '/threads/thread01/reviews/214/resume-deep', 2);
    });

    test('says it is ready to merge, lists why, compares the rounds and opens the merge menu', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running', (props) => {
            const tab = tabOf(props);
            tab.items = tab.items.map((item) => ({ ...item, state: item.state === 'left' ? 'left' : 'confirmed', stepId: null }));
            tab.rounds.push({ ...tab.rounds[0], key: 'r2', number: 2, at: '2026-12-18T23:59:00+00:00', verdict: 'Looks good', counts: { ...tab.rounds[0].counts, found: 0, confirmed: 4 } });
            tab.commits = [{ sha: 'c81d2e4', url: 'https://github.com/acme/app/pull/214/commits/c81d2e4', at: '2026-12-18T23:00:00+00:00', itemKeys: ['finding:1', 'thread:1'] }];
            tab.checks = { state: 'passed', passed: 14, total: 14 };
            Object.assign(props.reviews.pullRequests[0], { verdict: 'Looks good', round: 2, teammates: [{ login: 'priya-shah', state: 'approved', openThreads: 0 }] });
            if (props.reviews.address !== undefined) {
                props.reviews.address.questions = null;
                props.reviews.address.isAddressing = false;
            }
        });

        await expect(page.getByTestId('review-bar-status')).toContainText('Ready to merge. All 7 items settled, fixes confirmed, priya-shah approved, checks passed.');
        await page.getByTestId('review-bar-open-review').click();
        const tab = page.getByTestId('review-tab');
        await expect(tab.getByTestId('review-headline-title')).toHaveText('Ready to merge');
        await expect(tab.getByTestId('review-ready-checklist').locator('li')).toHaveText([/Every item settled/, /Fixes confirmed by Yak/, /priya-shah approved/, /Checks passed\s*14 of 14/]);

        await tab.getByTestId('review-timeline-compare-r2').hover();
        await expect(page.getByTestId('rich-tooltip')).toContainText('1 commit by Yak');
        await tab.getByTestId('review-timeline-compare-r2').click();
        await expect(tab.getByTestId('review-compare-commit-c81d2e4')).toContainText('c81d2e4');
        await expect(tab.getByTestId('review-compare-resolves-thread:1')).toBeVisible();

        await page.getByTestId('review-bar-primary').click();
        await expect(page.getByTestId('pull-request-popup')).toBeVisible();
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('the Review tab stacks the list and the detail, with a way back', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running');

        await expect(page.getByTestId('thread-phone-tab-review-count')).toHaveText('2');
        await page.getByTestId('thread-phone-tab-review').click();
        await page.getByTestId('review-yak-group').click();
        await page.getByTestId('review-item-finding:1').click();
        await expect(page.getByTestId('review-detail-fixed')).toContainText('Fixed, check pending');
        await expect(page.getByTestId('review-queue')).toBeHidden();
        await page.getByTestId('review-back').click();
        await expect(page.getByTestId('review-queue')).toBeVisible();
    });
});

test.describe('before, around and after a review', () => {
    test('says a review is queued, offers to review a skipped pull request once, keeps an answer that did not send, and reads a merged one as a record', async ({ yak, page }) => {
        const firstReview = (props: { reviews: ThreadReviews }, review: Partial<ThreadReviews['pullRequests'][number]>) => {
            Object.assign(props.reviews.pullRequests[0], { round: 0, verdict: null, ...review });
            Object.assign(tabOf(props), { items: [], rounds: [], commits: [] });
            if (props.reviews.address !== undefined) {
                props.reviews.address.questions = null;
            }
        };

        await yak.open('thread/reviews/address-running', (props) => firstReview(props, { state: 'queued' }));
        await expect(page.getByTestId('review-bar-status')).toHaveText('Review of #214 queued.');
        await expect(page.getByTestId('review-line-214')).toContainText('Review queued');
        await page.getByTestId('review-bar-open-review').click();
        await expect(page.getByTestId('review-empty-title')).toHaveText('Review starts in a moment');

        await yak.open('thread/reviews/address-running', (props) => firstReview(props, { state: 'skipped', skip: { code: 'fork', reason: 'From a fork' }, canReviewOnce: true }));
        await expect(page.getByTestId('review-bar')).toHaveCount(0);
        await expect(page.getByTestId('review-line-214')).toContainText('Skipped · fork');
        await page.getByTestId('overview-reviews-open').click();
        await expect(page.getByTestId('review-empty-title')).toHaveText('Not reviewed: opened from a fork');
        await page.getByTestId('review-once').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/reviews/214/once')).body.repo).toBe('acme/app');

        // A send that fails keeps the pick and the note, and says so.
        await yak.open('thread/reviews/address-running', (props) => {
            for (const step of props.reviews.address?.questions?.steps ?? []) {
                step.answer = { choices: [step.options[0].label], other: null, byName: 'Jane Cooper', at: '2026-03-02T09:29:00+00:00' };
            }
            const first = props.reviews.address?.questions?.steps[0];
            if (first !== undefined) {
                first.draft = { choices: [first.options[1].label], other: 'Use the team’s short name.' };
            }
        });
        yak.answer('POST', '/threads/thread01/review-questions/1/send', { status: 500, body: 'Server error' });
        await page.getByTestId('review-bar-primary').click();
        await expect(page.getByTestId('bar-option-s1-1')).toHaveAttribute('aria-checked', 'true');
        await expect(page.getByTestId('bar-decision-note')).toHaveValue('Use the team’s short name.');
        await page.getByTestId('bar-send-answers').click();
        await expect(page.getByTestId('bar-decision-error')).toContainText("Couldn't send. Your answer is kept.");
        await expect(page.getByTestId('bar-decision-note')).toHaveValue('Use the team’s short name.');

        await yak.open('thread/reviews/address-running', (props) => {
            props.reviews.pullRequests[0].pullRequest.state = 'merged';
        });
        await expect(page.getByTestId('review-bar')).toHaveCount(0);
        await expect(page.getByTestId('review-line-214')).toContainText('Merged');
        await page.getByTestId('overview-reviews-open').click();
        await expect(page.getByTestId('review-headline-title')).toHaveText('Merged');
        await expect(page.getByTestId('review-pr-state')).toHaveText('Merged');
        await page.getByTestId('review-item-finding:2').click();
        await expect(page.getByTestId('tab-option-s1-0')).toBeDisabled();
        await expect(page.getByTestId('tab-send-answers')).toHaveCount(0);
    });
});
