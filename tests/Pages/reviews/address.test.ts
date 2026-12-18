import type { AddressPlan, AddressQuestions, ReviewAddress, ThreadReviews } from '@/types/reviews';
import { expect, test } from '../support/yak.ts';

/* The tools, the store and who may answer are checked in tests/Feature/Threads/Reviews, the grouping and wording in reviewAddress.test.mjs. */

/** The address props of a saved thread page, which has them: thread reviews were on when it was saved. */
function addressOf(props: { reviews: ThreadReviews }): ReviewAddress {
    if (props.reviews.address === undefined) {
        throw new Error('The saved page has no address props.');
    }

    return props.reviews.address;
}

function planOf(props: { reviews: ThreadReviews }): AddressPlan {
    const { plan } = addressOf(props);

    if (plan === null) {
        throw new Error('The saved page has no plan.');
    }

    return plan;
}

function questionsOf(props: { reviews: ThreadReviews }): AddressQuestions {
    const { questions } = addressOf(props);

    if (questions === null) {
        throw new Error('The saved page has no questions.');
    }

    return questions;
}

test.describe('the plan of an address turn', () => {
    test('groups the items, posts an edited teammate reply, offers a PR comment for a failed one and takes a queued item off the plan', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running');

        const plan = page.getByTestId('address-plan');
        await expect(plan).toHaveAttribute('data-running', 'true');
        await expect(plan.getByTestId('address-plan-tier')).toHaveText('Careful');
        await expect(plan.locator('h3')).toHaveText(['Fixing now · 2', 'Already handled · 1', 'Your call · 1', 'From teammates · 2']);
        await expect(page.getByTestId('plan-item-status-1')).toHaveText('fixed in c81d2e4');
        await expect(page.getByTestId('plan-item-why-3')).toHaveText('The shared list has no usage columns yet.');
        await expect(page.getByTestId('address-plan-group-asking').getByRole('link')).toHaveAttribute('href', '#card-review-questions');
        await expect(page.getByTestId('address-round-1')).toHaveText('Addressed #214 · 3 fixed · 1 handled · 1 left · follow-up review requested');

        await expect(page.getByTestId('review-reply-5')).toContainText('Reply to priya-shah, ready to post');
        await page.getByTestId('review-reply-text-5').fill('Added the policy check in c81d2e4.');
        await page.getByTestId('review-reply-post-5').click();
        expect((await yak.waitForSent('PUT', '/threads/thread01/review-items/5/reply')).body.body).toBe('Added the policy check in c81d2e4.');
        expect((await yak.waitForSent('POST', '/threads/thread01/review-items/5/reply')).body.as_comment).toBeUndefined();

        await expect(page.getByTestId('review-reply-failed-6')).toHaveText("GitHub didn't take the reply");
        await expect(page.getByTestId('review-reply-post-6')).toHaveCount(0);
        await expect(page.getByTestId('review-reply-copy-6')).toHaveText('Copy text');
        await page.getByTestId('review-reply-as-comment-6').click();
        await expect.poll(() => yak.sentTo('POST', '/threads/thread01/review-items/6/reply').at(-1)?.body.as_comment).toBe(true);

        await expect(page.getByTestId('plan-item-take-off-1')).toHaveCount(0);
        await page.getByTestId('plan-item-take-off-2').click();
        await yak.waitForSent('POST', '/threads/thread01/review-items/2/take-off');
    });

    test('shows a posted reply as one line, and offers the follow-up pull request when the pull request was merged first', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running', (props) => {
            const plan = planOf(props);
            plan.closedNote = '#214 was merged before Yak finished.';
            Object.assign(plan.items[1], { status: 'skipped', why: 'The pull request was merged first.' });
            Object.assign(plan.items[4].reply ?? {}, { status: 'posted', canPost: false });
        });

        await expect(page.getByTestId('review-reply-posted-5')).toHaveText('Reply to priya-shah posted');
        await expect(page.getByTestId('review-reply-5')).toHaveCount(0);
        await expect(page.getByTestId('address-plan-closed')).toContainText('#214 was merged before Yak finished.');
        await page.getByTestId('address-plan-follow-up').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/messages')).body.message).toBe('Open a follow-up pull request for the 1 review item left on #214.');
    });
});

test.describe('the review question card', () => {
    test('saves a pick at once, takes every recommendation, marks a new and a withdrawn step, and sends once every step was seen', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running');

        await expect(page.getByTestId('review-questions')).toHaveAttribute('data-version', '2');
        await expect(page.getByTestId('review-question-why-s1')).toContainText('The finding asks which name people expect; both work.');
        await expect(page.getByTestId('review-question-finding-2')).toContainText('app/Exports/UsageCsv.php:19');
        await expect(page.getByTestId('review-question-option-s1-Team and date range')).toContainText('Recommended');
        await expect(page.getByTestId('review-question-option-s1-Team only')).not.toContainText('Recommended');
        await expect(page.getByTestId('review-questions-send')).toHaveCount(0);

        await page.getByTestId('review-question-option-s1-Team only').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/review-questions/1/answers')).body.answers).toEqual({ s1: { choices: ['Team only'], other: null } });

        await expect(page.getByTestId('review-questions-take-all')).toHaveText('Take all 2 recommendations');
        await page.getByTestId('review-questions-take-all').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/review-questions/1/answers', 2)).body.answers).toEqual({ s1: { choices: ['Team and date range'], other: null }, s2: { choices: ['Team first'], other: null } });

        await page.getByTestId('review-questions-next').click();
        await expect(page.getByTestId('review-question-new-s2')).toHaveText('New');
        await expect(page.getByTestId('review-questions-send')).toBeVisible();
        await page.getByTestId('review-questions-next').click();
        await expect(page.getByTestId('review-question-removed-s3')).toContainText('No longer asked: Priya resolved the thread on GitHub.');
        await expect(page.getByTestId('review-question-option-s3-Keep it')).toBeDisabled();

        await page.getByTestId('review-questions-send').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/review-questions/1/send')).body.version).toBe(2);
    });

    test('shows who answered a step, and leaves a viewer who cannot drive the thread with a read-only card', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running', (props) => {
            const questions = questionsOf(props);
            questions.steps[0].answer = { choices: ['Team only'], other: null, byName: 'Priya Shah', at: '2026-03-02T09:29:00+00:00' };
            questions.canAnswer = false;
        });

        await expect(page.getByTestId('review-question-answered-s1')).toHaveText('Answered by Priya Shah');
        await expect(page.getByTestId('review-question-option-s1-Team only')).toHaveAttribute('aria-checked', 'true');
        await expect(page.getByTestId('review-question-option-s1-Team only')).toBeDisabled();
        await expect(page.getByTestId('review-questions-take-all')).toHaveCount(0);
    });
});

test('a quick review ticks the nits, applies the ticked fixes and shows the applied round as one line', async ({ yak, page }) => {
    await yak.open('thread/reviews/address-quick');

    await expect(page.getByTestId('address-round-1')).toHaveText('Applied 2 fixes to #214 · 1 skipped · in 1f2e3d4 · tests pass');
    await expect(page.getByTestId('review-apply-tick-1')).not.toBeChecked();
    await expect(page.getByTestId('review-apply-tick-2')).toBeChecked();
    await expect(page.getByTestId('review-apply-tick-3')).toBeChecked();
    await expect(page.getByTestId('review-apply-button')).toHaveText('Apply 2 fixes');

    await page.getByTestId('review-apply-tick-1').check();
    await page.getByTestId('review-apply-tick-3').uncheck();
    await page.getByTestId('review-apply-button').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/reviews/214/apply');
    expect([...sent.body.findings].sort()).toEqual([1, 2]);
    expect(sent.body.repo).toBe('acme/app');
});

test('the review page of a pull request links to the thread that holds it', async ({ yak, page }) => {
    await yak.open('pr-reviews/for-pr', (props) => {
        props.threadHold = { isHeld: true, threadUrl: '/threads/thread01', startUrl: null };
    });

    await expect(page.getByTestId('thread-hold-callout')).toHaveAttribute('data-held', 'true');
    await expect(page.getByTestId('thread-hold-open')).toHaveAttribute('href', '/threads/thread01');
});

test('the new-thread page starts with the reviewed pull request picked and the request filled in', async ({ yak, page }) => {
    await yak.open('new-thread/ready', (props) => {
        props.addressStart = { work: { repo: 'acme/app', branch: 'yak/fix-214', pullRequest: { number: 214, title: 'Export usage as CSV' }, thread: null }, text: 'Address the review feedback on #214' };
    });

    await expect(page.getByTestId('new-thread-page')).toContainText('Address the review feedback on #214');
    await expect(page.getByTestId('new-thread-page')).toContainText('#214');
});
