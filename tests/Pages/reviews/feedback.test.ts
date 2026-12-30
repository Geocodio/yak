import type { Page } from 'playwright/test';
import type { ThreadReviews } from '@/types/reviews';
import { expect, test } from '../support/yak.ts';

/* The words of each state are checked in feedbackWords.test.mjs, what the server decides in TeammateFeedbackTest. Here: what the tab and the conversation show and what a press sends. */

const REPLY = '/threads/thread01/feedback/reply';
const CHOOSE = '/threads/thread01/feedback/choose';
const AGAIN = '/threads/thread01/feedback/ask-again';
const SYNC = '/threads/thread01/feedback/sync';
const ITEMS = '/threads/thread01/review-items';
const PULL = { repo: 'acme/app', number: 214 };

const openTab = (page: Page) => page.getByTestId('thread-header-pr-review').click();
const feedbackOf = (props: { reviews: ThreadReviews }) => {
    const feedback = props.reviews.tabs?.[0].feedback;

    if (feedback === undefined) {
        throw new Error('The saved page has no feedback.');
    }

    return feedback;
};

/** While the tab opens the browser can miss the typing; the text on the screen is what counts. */
const typeReply = (page: Page, words: string) => expect(async () => {
    const text = page.locator('[data-testid^="feedback-reply-text-"]');
    await text.fill(words);
    await expect(text).toHaveValue(words, { timeout: 500 });
}).toPass();

test('people stand before Yak, and a press on one shows only that one', async ({ yak, page }) => {
    await yak.open('thread/feedback/question');
    await openTab(page);

    await expect(page.getByTestId('review-status-title')).toHaveText('Priya asks you something');
    await expect(page.getByTestId('feedback-person-priya-shah').getByTestId('feedback-verdict-priya-shah')).toHaveText('Asked for changes');
    await expect(page.getByTestId('feedback-yak-done')).toHaveText('2 fixed');
    await expect(page.locator('[data-testid="feedback-person-priya-shah"] ~ [data-testid="feedback-yak"]')).toHaveCount(1);

    await page.getByTestId('feedback-filter-yak').click();
    await expect(page.getByTestId('feedback-filter-yak')).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByTestId('feedback-person-priya-shah')).toHaveCount(0);
    await expect(page.getByTestId('review-queue').getByRole('button')).toHaveCount(2);

    // The button on top brings the person back to what waits.
    await page.getByTestId('review-status-action').click();
    await expect(page.locator('[data-testid^="feedback-reply-text-"]')).toBeFocused();
});

test('an answer goes out only after a press, with the text as the person left it', async ({ yak, page }) => {
    await yak.open('thread/feedback/question');
    await openTab(page);
    const text = page.locator('[data-testid^="feedback-reply-text-"]');
    await expect(text).toHaveValue(/The usage page leaves them out/);
    expect(yak.sentTo('POST', REPLY)).toHaveLength(0);

    let answer = (): void => undefined;
    const held = new Promise<void>((resolve) => { answer = resolve; });
    yak.answer('POST', REPLY, async () => {
        await held;
        Object.assign(feedbackOf(yak.props).items.find(({ state }) => state === 'answer')!, { state: 'answered', isOpen: false, reply: null });
    });
    await typeReply(page, 'They are gone from the invoice too.');
    await page.getByRole('button', { name: 'Send as you' }).click();
    await expect(page.locator('[data-testid^="feedback-item-"][data-state="posting"]')).toContainText('Posting');
    await expect(page.getByRole('button', { name: 'Send as you' })).toHaveCount(0);
    answer();

    await expect(page.locator('[data-testid^="feedback-item-"][data-state="answered"]')).toHaveCount(1);
    expect(yak.sentTo('POST', REPLY).map(({ body }) => body)).toEqual([{ ...PULL, key: 'thread:2', body: 'They are gone from the invoice too.' }]);
});

test('without a connected account the button connects it and the text stays', async ({ yak, page }) => {
    await yak.open('thread/feedback/question', (props) => {
        feedbackOf(props).canSendAsPerson = false;
    });
    await openTab(page);
    const text = page.locator('[data-testid^="feedback-reply-text-"]');
    await typeReply(page, 'My own words');
    await expect(page.getByRole('button', { name: 'Connect GitHub to send' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Send as you' })).toHaveCount(0);

    await page.reload();
    await openTab(page);
    await expect(text).toHaveValue('My own words');
});

test('an old text of the person never passes for the newer answer of Yak', async ({ yak, page }) => {
    await yak.open('thread/feedback/question');
    await openTab(page);
    const text = page.locator('[data-testid^="feedback-reply-text-"]');
    await typeReply(page, 'My own words');

    Object.assign(feedbackOf(yak.props).items.find(({ state }) => state === 'answer')!.reply!, { body: 'A newer answer.' });
    await page.reload();
    await openTab(page);
    await expect(text).toHaveValue('My own words');
    await expect(page.getByLabel('Your own text. The reply here changed since you wrote it.')).toBeVisible();
    await page.getByRole('button', { name: 'Use the new reply' }).click();
    await expect(text).toHaveValue('A newer answer.');
    await expect(page.getByLabel('Yak wrote an answer. Change it, or send it as you.')).toBeVisible();
});

test('a reply that GitHub refused keeps its text and can be tried again', async ({ yak, page }) => {
    await yak.open('thread/feedback/refused');
    await openTab(page);

    await expect(page.getByTestId('review-status-title')).toHaveText('Your reply did not post');
    await expect(page.getByTestId('review-bar-title')).toHaveText('Your reply did not post');
    await expect(page.locator('[data-testid^="feedback-reply-text-"]')).toHaveValue('Yes, only the switcher hides it.');
    await expect(page.getByRole('button', { name: 'Copy the text' })).toBeVisible();
    await page.getByRole('button', { name: 'Try again' }).click();
    expect((await yak.waitForSent('POST', REPLY)).body).toEqual({ ...PULL, key: 'thread:1', body: 'Yes, only the switcher hides it.' });
});

test('a choice between two people sends whose way it is and why', async ({ yak, page }) => {
    await yak.open('thread/feedback/clash');
    await expect(page.getByTestId('review-bar-title')).toHaveText('Priya and Sam want different things');
    await expect(page.getByTestId('review-bar-action')).toHaveText('Choose');
    await openTab(page);
    const choice = page.getByTestId('feedback-choice');

    await expect(page.getByTestId('feedback-option-priya-shah')).toContainText('Sam gets a reply with your reason');
    await expect(choice.getByRole('button', { name: 'Choose' })).toBeDisabled();
    await choice.getByRole('radio', { name: /^Priya/ }).check();
    await choice.getByLabel(/^Why/).fill('Big exports take minutes');
    await choice.getByRole('button', { name: 'Choose' }).click();

    expect((await yak.waitForSent('POST', CHOOSE)).body).toMatchObject({ ...PULL, login: 'priya-shah', reason: 'Big exports take minutes' });
});

test('what somebody from outside wrote waits for a press, which carries the text on the screen', async ({ yak, page }) => {
    // A second part so short that the first sentence looks complete.
    const { props } = await yak.open('thread/feedback/outside', (saved) => {
        Object.assign(feedbackOf(saved).items[0], { sentence: 'Can you accept that too?', html: '<p>Can you accept that too?</p><p>x</p>' });
    });
    await openTab(page);
    await expect(page.getByTestId('feedback-detail-comment:1').locator('p', { hasText: /^x$/ })).toBeVisible();

    await expect(page.getByTestId('feedback-outside-casey-dev')).toBeVisible();
    await expect(page.locator('[data-testid^="feedback-hint-"]')).toHaveText('casey-dev is not in your team, so Yak does nothing until you say so.');
    await page.getByRole('button', { name: 'Let Yak fix it' }).click();
    expect((await yak.waitForSent('POST', ITEMS)).body).toMatchObject({ action: 'fix', key: 'comment:1', hash: feedbackOf(props).items[0].textHash });
});

test('a press that the server refuses is taken back with its reason', async ({ yak, page }) => {
    await yak.open('thread/feedback/unclear');
    await openTab(page);
    yak.answer('POST', ITEMS, () => {
        yak.props.flash = { ...yak.props.flash, error: 'The comment changed.' };
    });
    await page.getByRole('button', { name: 'Let Yak fix it' }).click();
    await expect(page.locator('[data-testid^="feedback-refusal-"]')).toContainText('The comment changed.');
    await expect(page.locator('[data-testid^="feedback-word-"]')).toHaveText('You decide');
});

test('only a press asks somebody to look again', async ({ yak, page }) => {
    await yak.open('thread/feedback/answered');
    await openTab(page);
    expect(yak.sentTo('POST', AGAIN)).toHaveLength(0);
    await page.getByRole('button', { name: 'Ask Priya to look again' }).click();
    expect((await yak.waitForSent('POST', AGAIN)).body).toEqual({ ...PULL, login: 'priya-shah' });
});

test('the tab reads GitHub once when nothing is known, and says what it knew when GitHub does not answer', async ({ yak, page }) => {
    await yak.open('thread/feedback/loading');
    await openTab(page);
    await expect(page.getByTestId('feedback-loading')).toBeVisible();
    await expect(page.getByTestId('feedback-nobody')).toHaveCount(0);
    await yak.waitForSent('POST', SYNC);
    expect(yak.sentTo('POST', SYNC)).toHaveLength(1);
});

test('when GitHub does not answer, the tab says when it knew this', async ({ yak, page }) => {
    await yak.open('thread/feedback/failed');
    await openTab(page);
    await expect(page.getByTestId('feedback-load-failed')).toContainText('GitHub does not answer. This is what Yak knew at 9:05 AM.');
    yak.answer('POST', SYNC, () => {
        feedbackOf(yak.props).load = 'retrying';
    });
    await page.getByTestId('feedback-retry').click();
    await yak.waitForSent('POST', SYNC);
    await expect(page.getByRole('button', { name: 'Trying again' })).toBeDisabled();
    await expect(page.getByTestId('feedback-person-priya-shah')).toBeVisible();
});

test('a merged pull request can be read, not changed', async ({ yak, page }) => {
    await yak.open('thread/feedback/merged', (props) => {
        // GitHub can merge while a comment still waits.
        Object.assign(feedbackOf(props).items[0], { state: 'open', isOpen: true });
        feedbackOf(props).people[0].open = 1;
    });
    await page.getByRole('article', { name: 'Priya approved it' }).getByRole('button', { name: 'Open' }).click();
    await page.getByTestId('feedback-filter-priya-shah').click();
    await expect(page.locator('[data-testid^="feedback-detail-"]')).toContainText('We could show the date of the invite as well');
    await expect(page.locator('[data-testid^="feedback-detail-"]').getByRole('button')).toHaveCount(0);
    await expect(page.getByTestId('feedback-tab-badge')).toHaveCount(0);
    await expect(page.getByTestId('feedback-filter-all')).toHaveText('All');
});

test('a thread that does not own the pull request shows what people said and answers nobody', async ({ yak, page }) => {
    await yak.open('thread/feedback/question', (props) => {
        props.reviews.pullRequests[0].isPrimary = false;
    });
    await openTab(page);

    const detail = page.locator('[data-testid^="feedback-detail-"]');
    await expect(detail).toContainText('The usage page leaves them out');
    await expect(detail.getByRole('button')).toHaveCount(0);
    await expect(page.locator('[data-testid^="feedback-reply-text-"]')).toHaveCount(0);
    await expect(page.getByTestId('review-status-action')).toHaveCount(0);
});

test('a thread that does not own the pull request can still merge it after an approval', async ({ yak, page }) => {
    await yak.open('thread/feedback/approved', (props) => {
        props.reviews.pullRequests[0].isPrimary = false;
    });
    await openTab(page);

    await expect(page.getByTestId('review-status')).toHaveAttribute('data-headline', 'approved');
    await expect(page.getByTestId('review-status-action')).toHaveText(/Merge/);
});

test('a reply that waits under a fix shows the commit and offers to revert it', async ({ yak, page }) => {
    await yak.open('thread/feedback/question', (props) => {
        Object.assign(feedbackOf(props).items.find(({ state }) => state === 'answer')!, { isFixed: true, sha: 'b72d4f1', commitUrl: 'https://github.com/acme/app/pull/214/commits/b72d4f1' });
    });
    await openTab(page);

    const detail = page.locator('[data-testid^="feedback-detail-"]');
    await expect(detail.getByRole('link', { name: 'See the change b72d4f1' })).toBeVisible();
    await expect(detail.getByRole('button', { name: 'Revert' })).toBeVisible();
    await expect(detail.getByRole('button', { name: 'Change the code instead' })).toHaveCount(0);
});

test('a review is one entry of the conversation that opens the tab on what waits', async ({ yak, page }) => {
    await yak.open('thread/feedback/question');
    const entry = page.getByRole('article', { name: 'Priya asked for changes' });

    await expect(entry).toHaveCount(1);
    await expect(entry).toContainText('Good start. One thing I do not understand, and two small ones.');
    await expect(entry).toContainText('1 comment waits for you');
    await expect(page.getByTestId('feedback-fixed')).toContainText("Yak fixed 1 of Priya's comments · b72d4f1");
    await entry.getByRole('button', { name: 'Open' }).click();
    await expect(page.locator('[data-testid^="feedback-reply-text-"]')).toBeFocused();
});

test('a review that arrives while the page is open is said to a screen reader', async ({ yak, page }) => {
    await yak.open('thread/feedback/question', (props) => {
        feedbackOf(props).events = [];
    });
    await expect(page.getByTestId('feedback-announcer')).toHaveText('');
    feedbackOf(yak.props).events = [{ key: 'feedback-review:9', kind: 'reviewed', at: '2026-03-02T09:30:00+00:00', author: feedbackOf(yak.props).people[0].author, isOutside: false, verdict: 'approved', url: null, html: '<p>Good.</p>', itemKeys: [], more: 0, count: 0, total: 1, sha: null, commitUrl: null }];
    yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'review-came' });
    await expect(page.getByTestId('feedback-announcer')).toHaveText('Priya approved it');
});

test('the tab itself shows who waits and how much is open', async ({ yak, page }) => {
    await yak.open('thread/feedback/many');
    await expect(page.getByTestId('thread-dock-toggle-review').getByTestId('feedback-tab-badge')).toContainText('Sam waits for an answer, 9 open');
    await openTab(page);
    // What is finished folds away, and comes back on request.
    await expect(page.getByTestId('feedback-person-priya-shah').locator('[data-testid^="feedback-item-"]')).toHaveCount(8);
    await page.getByTestId('feedback-show-done-priya-shah').click();
    await expect(page.getByTestId('feedback-person-priya-shah').locator('[data-testid^="feedback-item-"]')).toHaveCount(34);
});

test('a link to a line opens the files of the review page', async ({ yak, page }) => {
    await yak.open('thread/feedback/question');
    await openTab(page);
    await expect(page.locator('[data-testid^="feedback-open-line-"]')).toHaveAttribute('href', '/reviews/acme/app/214?file=app%2FExports%2FAuditLogCsv.php&line=26');
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

    test('the tab fits, and every button is big enough for a thumb', async ({ yak, page }) => {
        await yak.open('thread/feedback/many');
        await page.getByTestId('thread-phone-tab-review').click();
        await expect(page.getByTestId('review-status-title')).toHaveText('Sam asks you something');
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
        const small = await page.getByTestId('review-tab').locator('button:visible').evaluateAll((buttons) => buttons.filter((button) => button.getBoundingClientRect().height < 44).map((button) => button.textContent));
        expect(small).toEqual([]);
    });
});
