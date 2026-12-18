import type { AddressPlan, AddressQuestions, ReviewAddress, ThreadReviews } from '@/types/reviews';
import { expect, test } from '../support/yak.ts';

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
    test('groups the items, words their state and takes a queued one off the plan', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running');

        const plan = page.getByTestId('address-plan');
        await expect(plan).toHaveAttribute('data-running', 'true');
        await expect(plan).toContainText('Addressing review feedback');
        await expect(plan.getByTestId('address-plan-tier')).toHaveText('Careful');
        await expect(plan.locator('h3')).toHaveText(['Fixing now · 2', 'Already handled · 1', 'Your call · 1', 'From teammates · 2']);
        await expect(page.getByTestId('plan-item-status-1')).toHaveText('fixed in c81d2e4');
        await expect(page.getByTestId('plan-item-why-3')).toHaveText('The shared list has no usage columns yet.');
        await expect(page.getByTestId('address-plan-group-asking').getByRole('link')).toHaveAttribute('href', '#card-review-questions');
        await expect(page.getByTestId('plan-item-take-off-1')).toHaveCount(0);

        await page.getByTestId('plan-item-take-off-2').click();
        await yak.waitForSent('POST', '/threads/thread01/review-items/2/take-off');
    });

    test('offers the follow-up pull request when the pull request was merged first', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running', (props) => {
            const plan = planOf(props);
            plan.closedNote = '#214 was merged before Yak finished.';
            Object.assign(plan.items[1], { status: 'skipped', why: 'The pull request was merged first.' });
        });

        await expect(page.getByTestId('address-plan-closed')).toContainText('#214 was merged before Yak finished.');
        await page.getByTestId('address-plan-follow-up').click();

        const sent = await yak.waitForSent('POST', '/threads/thread01/messages');
        expect(sent.body.message).toBe('Open a follow-up pull request for the 1 review item left on #214.');
    });

    test('lets a person edit a teammate reply and post it', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running');

        const reply = page.getByTestId('review-reply-5');
        await expect(reply).toHaveAttribute('data-status', 'ready');
        await expect(reply).toContainText('Reply to priya-shah, ready to post');
        await page.getByTestId('review-reply-text-5').fill('Added the policy check in c81d2e4.');
        await page.getByTestId('review-reply-post-5').click();

        const saved = await yak.waitForSent('PUT', '/threads/thread01/review-items/5/reply');
        expect(saved.body.body).toBe('Added the policy check in c81d2e4.');
        const posted = await yak.waitForSent('POST', '/threads/thread01/review-items/5/reply');
        expect(posted.body.as_comment).toBeUndefined();
    });

    test('offers a PR comment and the text when GitHub did not take the reply', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running');

        await expect(page.getByTestId('review-reply-6')).toHaveAttribute('data-status', 'failed');
        await expect(page.getByTestId('review-reply-failed-6')).toHaveText("GitHub didn't take the reply");
        await expect(page.getByTestId('review-reply-post-6')).toHaveCount(0);
        await expect(page.getByTestId('review-reply-copy-6')).toHaveText('Copy text');

        await page.getByTestId('review-reply-as-comment-6').click();
        const sent = await yak.waitForSent('POST', '/threads/thread01/review-items/6/reply');
        expect(sent.body.as_comment).toBe(true);
    });

    test('shows a posted reply as one line', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running', (props) => {
            Object.assign(planOf(props).items[4].reply ?? {}, { status: 'posted', canPost: false });
        });

        await expect(page.getByTestId('review-reply-posted-5')).toHaveText('Reply to priya-shah posted');
        await expect(page.getByTestId('review-reply-5')).toHaveCount(0);
    });

    test('shows a finished round as one line', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running');

        await expect(page.getByTestId('address-round-1')).toHaveText('Addressed #214 · 3 fixed · 1 handled · 1 left · follow-up review requested');
    });
});

test.describe('the review question card', () => {
    test('shows the recommendation, why Yak asks and the finding, and saves each pick at once', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running');

        const card = page.getByTestId('review-questions');
        await expect(card).toHaveAttribute('data-version', '2');
        await expect(page.getByTestId('review-question-why-s1')).toContainText('The finding asks which name people expect; both work.');
        await expect(page.getByTestId('review-question-finding-2')).toContainText('app/Exports/UsageCsv.php:19');
        await expect(page.getByTestId('review-question-option-s1-Team and date range')).toContainText('Recommended');
        await expect(page.getByTestId('review-question-option-s1-Team only')).not.toContainText('Recommended');

        await page.getByTestId('review-question-option-s1-Team only').click();
        const sent = await yak.waitForSent('POST', '/threads/thread01/review-questions/1/answers');
        expect(sent.body.answers).toEqual({ s1: { choices: ['Team only'], other: null } });
    });

    test('takes every recommendation of the open steps at once', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running');

        await page.getByTestId('review-questions-take-all').click();

        const sent = await yak.waitForSent('POST', '/threads/thread01/review-questions/1/answers');
        expect(sent.body.answers).toEqual({ s1: { choices: ['Team and date range'], other: null }, s2: { choices: ['Team first'], other: null } });
    });

    test('marks a new step and a step Yak no longer asks, and sends once every step was seen', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-running');

        await expect(page.getByTestId('review-questions-take-all')).toHaveText('Take all 2 recommendations');
        await expect(page.getByTestId('review-questions-send')).toHaveCount(0);

        await page.getByTestId('review-questions-next').click();
        await expect(page.getByTestId('review-question-new-s2')).toHaveText('New');
        await expect(page.getByTestId('review-questions-send')).toBeVisible();

        await page.getByTestId('review-questions-next').click();
        await expect(page.getByTestId('review-question-removed-s3')).toContainText('No longer asked: Priya resolved the thread on GitHub.');
        await expect(page.getByTestId('review-question-option-s3-Keep it')).toBeDisabled();

        await page.getByTestId('review-questions-send').click();
        const sent = await yak.waitForSent('POST', '/threads/thread01/review-questions/1/send');
        expect(sent.body.version).toBe(2);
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

test.describe('a quick review', () => {
    test('ticks the nits and applies the ticked fixes', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-quick');

        await expect(page.getByTestId('review-apply-tick-1')).not.toBeChecked();
        await expect(page.getByTestId('review-apply-tick-2')).toBeChecked();
        await expect(page.getByTestId('review-apply-tick-3')).toBeChecked();
        await expect(page.getByTestId('review-apply-button')).toHaveText('Apply 2 fixes');

        await page.getByTestId('review-apply-tick-1').check();
        await page.getByTestId('review-apply-tick-3').uncheck();
        await expect(page.getByTestId('review-apply-button')).toHaveText('Apply 2 fixes');
        await page.getByTestId('review-apply-button').click();

        const sent = await yak.waitForSent('POST', '/threads/thread01/reviews/214/apply');
        expect([...sent.body.findings].sort()).toEqual([1, 2]);
        expect(sent.body.repo).toBe('acme/app');
    });

    test('offers no Apply once Yak is addressing the feedback', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-quick', (props) => {
            addressOf(props).quickApply = [];
        });

        await expect(page.getByTestId('review-apply-tick-1')).toHaveCount(0);
        await expect(page.getByTestId('review-apply')).toHaveCount(0);
    });

    test('shows the applied round as one line', async ({ yak, page }) => {
        await yak.open('thread/reviews/address-quick');

        await expect(page.getByTestId('address-round-1')).toHaveText('Applied 2 fixes to #214 · 1 skipped · in 1f2e3d4 · tests pass');
    });
});

test.describe('the review page of a pull request', () => {
    test('links to the thread that holds the pull request', async ({ yak, page }) => {
        await yak.open('pr-reviews/for-pr-thread-hold');

        await expect(page.getByTestId('thread-hold-callout')).toHaveAttribute('data-held', 'true');
        await expect(page.getByTestId('thread-hold-open')).toHaveAttribute('href', '/threads/thread01');
    });

    test('offers to work through the review in a new thread when no thread holds it', async ({ yak, page }) => {
        await yak.open('pr-reviews/for-pr-thread-hold', (props) => {
            props.threadHold = { isHeld: false, threadUrl: null, startUrl: '/threads/new?address=acme%2Fapp%23214' };
        });

        await expect(page.getByTestId('thread-hold-callout')).toHaveAttribute('data-held', 'false');
        await expect(page.getByTestId('thread-hold-start')).toHaveAttribute('href', '/threads/new?address=acme%2Fapp%23214');
    });
});

test('the new-thread page starts with the reviewed pull request picked and the request filled in', async ({ yak, page }) => {
    await yak.open('new-thread/address-start');

    await expect(page.getByTestId('new-thread-page')).toContainText('Address the review feedback on #214');
    await expect(page.getByTestId('new-thread-page')).toContainText('#214');
});
