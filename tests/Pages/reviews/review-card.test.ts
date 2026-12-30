import type { Page } from 'playwright/test';
import type { ReviewStatus } from '@/threads/reviewStatus';
import type { ThreadReviews } from '@/types/reviews';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';

/* Which review is a card, and how its thread is divided, is checked in reviewCard.test.mjs. Here: what the card shows, and when it moves. */

type Props = { reviews: ThreadReviews };

/** Puts the pull request in a status, and tells the page, as the server does when CI ends or a review is posted. */
function turn(yak: Yak, key: ReviewStatus['key'], blockers: ReviewStatus['blockers'] = []): void {
    for (const holder of [yak.props.reviews.pullRequests[0], yak.props.reviews.tabs[0]]) {
        holder.status = { ...holder.status, key, tone: key === 'reviewing' ? 'work' : 'good', blockers };
    }

    yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: `reviews-${key}` });
}

const waitsForCi = ({ reviews }: Props): void => {
    for (const holder of [...reviews.pullRequests, ...(reviews.tabs ?? [])]) {
        (holder as { status: ReviewStatus }).status.blockers = [{ kind: 'teammate', name: 'Priya' }, { kind: 'checks_running', name: null }];
    }
};
const cleanReview: ThreadReviews['events'][number] = { key: '214-review-9', kind: 'review_posted', at: '2026-03-02T09:30:00+00:00', pullRequest: { number: 214, url: 'https://github.com/acme/app/pull/214', repo: 'acme/app' }, sha: 'a41c9e2', round: 2, confirmed: 0, isFollowUp: false, verdict: 'Looks good', verdictTone: 'ok', summaryHtml: '', githubUrl: null, totalFindings: 0, mustFix: 0, findings: [], added: 0, withdrawn: 0, failure: null };
const parts = (page: Page) => ({ card: page.getByTestId('review-result-card'), title: page.getByTestId('review-card-title'), checks: page.getByTestId('review-card-checks').getByRole('listitem'), merge: page.getByTestId('review-card-merge'), thread: page.getByTestId('review-card-thread').locator('svg').first() });
/** How each part of the thread stands, in the order of the checks. */
const threadOf = (page: Page) => page.getByTestId('review-card-thread').locator('.review-thread-part').evaluateAll((elements) => elements.map((element) => (element as SVGElement).dataset.state));
/** Counts the frames in which the drawing of Yak changed, from now on. */
const watchYak = (page: Page) => page.getByTestId('review-result-card').getByTestId('yak-head').evaluate((head) => {
    const holder = window as unknown as { moves: number };
    holder.moves = 0;
    new MutationObserver(() => holder.moves++).observe(head, { subtree: true, attributes: true });
});
/** Counts the parts of a thread that the browser started to draw, from now on. */
const watchThread = (page: Page) => page.evaluate(() => {
    const holder = window as unknown as { draws: number };
    holder.draws = 0;
    document.addEventListener('transitionrun', ({ target }) => {
        holder.draws += (target as Element).matches('.review-thread-part') ? 1 : 0;
    });
});
const drawsOf = (page: Page) => page.evaluate(() => (window as unknown as { draws: number }).draws);
const movesOf = (page: Page) => page.evaluate(() => (window as unknown as { moves: number }).moves);

test('a reviewed pull request says what is missing, and has no Merge button', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewed', waitsForCi);
    const { title, checks, merge } = parts(page);

    await expect(title).toHaveText('Yak checked #214');
    await expect(checks).toHaveText(['Yak: done', 'CI: running', 'Priya: waiting']);
    await expect.poll(() => threadOf(page)).toEqual(['done', 'running', 'waiting']);
    await expect(merge).toHaveCount(0);
});

test('the bar leaves Merge to the card, and keeps it when there is no card', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-ready');
    await expect(parts(page).merge).toBeVisible();
    // Nothing is left to say or do below the card, so the bar is folded away and out of reach of the keyboard.
    await expect(page.getByTestId('review-bar-fold')).toHaveJSProperty('inert', true);
    await expect(page.getByTestId('review-bar-fold')).toHaveCSS('opacity', '0');
    await expect.poll(async () => (await page.getByTestId('review-bar').boundingBox())?.height).toBeLessThanOrEqual(2);

    await yak.open('thread/reviews/state-ready', ({ reviews }) => {
        reviews.events[reviews.events.length - 1].totalFindings = 2;
    });
    await expect(page.getByTestId('review-bar-action')).toHaveText('Merge');
    await expect(parts(page).card).toHaveCount(0);
});

test('the bar has Merge while a pinned question lies over the card', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    const { openQuestions } = savedPage('thread/conversation/question').props;
    await yak.open('thread/reviews/state-ready', (props) => Object.assign(props, { openQuestions }));
    const { card } = parts(page);
    const barMerge = page.getByTestId('review-bar-action');
    await expect(page.getByTestId('thread-questions')).toHaveAttribute('data-pinned', 'true');

    // The saved thread is short, so space around the card lets it scroll to a place behind the question.
    await card.evaluate((element) => {
        for (const side of ['before', 'after'] as const) {
            const spacer = document.createElement('div');
            spacer.style.cssText = 'height: 100vh; flex: none';
            element[side](spacer);
        }
    });
    // Above means clear of the question also while the bar is open, which moves the question up.
    // The thread follows its end when it grows, which can undo a scroll that comes too early.
    const scrollCardTo = (place: 'behind' | 'above') => expect(async () => {
        const distance = await card.evaluate(async (element, to) => {
            const questions = document.getElementById('thread-questions')!;
            const left = () => (to === 'behind' ? element.getBoundingClientRect().top - questions.getBoundingClientRect().top - 20 : element.getBoundingClientRect().bottom - questions.getBoundingClientRect().top + 140);
            element.closest('.thread-scroller')!.scrollTop += left();
            await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));

            return Math.abs(left());
        }, place);
        expect(distance).toBeLessThan(3);
    }).toPass();

    await scrollCardTo('above');
    await expect(barMerge).toHaveCount(0);
    await scrollCardTo('behind');
    await expect(barMerge).toHaveText('Merge');
});

test('the bar has Merge again once the card is scrolled away', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1280, height: 520 });
    await yak.open('thread/reviews/state-ready');
    const { card } = parts(page);
    const barMerge = page.getByTestId('review-bar-action');
    await card.scrollIntoViewIfNeeded();
    await expect(barMerge).toHaveCount(0);

    await card.evaluate((element) => {
        // The saved thread is short, so one screen of space above the card lets scrolling up take it fully out of view.
        const spacer = document.createElement('div');
        spacer.style.height = '100vh';
        element.before(spacer);
        let scroller = element.parentElement;

        while (scroller !== null && (scroller.scrollHeight <= scroller.clientHeight || getComputedStyle(scroller).overflowY === 'visible')) {
            scroller = scroller.parentElement;
        }

        scroller?.scrollTo({ top: 0, behavior: 'instant' });
    });
    await expect(card).not.toBeInViewport();
    await expect(barMerge).toHaveText('Merge');

    await card.scrollIntoViewIfNeeded();
    await expect(barMerge).toHaveCount(0);
});

test('a thread that opens on a ready pull request shows the closed thread and stands still', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-ready');
    const { title, checks, merge, thread } = parts(page);

    await expect(title).toHaveText('#214 is ready to merge');
    await expect(checks).toHaveText(['Yak: done', 'CI: done', 'Priya: done']);
    await expect.poll(() => threadOf(page)).toEqual(['done', 'done', 'done']);
    await expect(thread).not.toHaveClass(/review-thread-new/);

    await merge.click();
    await expect(page.getByTestId('pull-request-popup')).toBeVisible();
});

test('when CI passes the thread closes, Yak nods and Merge is there at once', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewed', waitsForCi);
    const { title, merge } = parts(page);
    await expect(title).toBeVisible();
    await watchYak(page);
    await watchThread(page);
    expect(await movesOf(page)).toBe(0);

    turn(yak, 'ready');

    await expect(title).toHaveText('#214 is ready to merge');
    await expect(merge).toBeVisible();
    await expect.poll(() => threadOf(page)).toEqual(['done', 'done']);
    await expect.poll(() => movesOf(page)).toBeGreaterThan(0);
    await expect.poll(() => drawsOf(page)).toBeGreaterThan(0);
});

test('a review that comes in while the page is open draws its thread once', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewing', ({ reviews }) => {
        reviews.events = [];
    });
    await expect(page.getByTestId('review-bar-title')).toHaveText('Yak is checking it');
    const { card, title, merge, thread } = parts(page);
    await expect(card).toHaveCount(0);
    await watchThread(page);

    yak.props.reviews.events = [cleanReview];
    turn(yak, 'reviewed', [{ kind: 'checks_running', name: null }]);
    await expect(thread).toHaveClass(/review-thread-new/);
    await expect.poll(() => drawsOf(page)).toBeGreaterThan(0);

    // CI that passes right after it is not held back.
    turn(yak, 'ready');
    await expect(title).toHaveText('#214 is ready to merge');
    await expect(merge).toBeVisible();
});

test('reduced motion shows the result without movement', async ({ yak, page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await yak.open('thread/reviews/state-reviewed', waitsForCi);
    const { thread, merge } = parts(page);
    await expect(thread).toBeVisible();
    const moving = () => thread.evaluate((svg) => svg.getAnimations({ subtree: true }).length);
    expect(await moving()).toBe(0);

    turn(yak, 'ready');

    await expect(merge).toBeVisible();
    await expect.poll(() => threadOf(page)).toEqual(['done', 'done']);
    expect(await moving()).toBe(0);
});

test('a pull request that is no longer ready shows the broken part and takes Merge away', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-ready');
    await expect(parts(page).merge).toBeVisible();

    turn(yak, 'reviewed', [{ kind: 'checks', name: null }]);

    await expect(parts(page).merge).toHaveCount(0);
    await expect(parts(page).checks).toHaveText(['Yak: done', 'CI: failed', 'Priya: done']);
    await expect.poll(() => threadOf(page)).toEqual(['done', 'failed', 'done']);
});

test('new commits fold the card to a line of history', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-ready');
    const lines = page.getByTestId('review-history-review');
    await expect(parts(page).card).toHaveCount(1);
    const before = await lines.count();

    turn(yak, 'unreviewed_commits');

    await expect(parts(page).card).toHaveCount(0);
    await expect(lines).toHaveCount(before + 1);
});

test('only the newest clean review of a pull request is a card', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-ready', ({ reviews }) => {
        reviews.events = reviews.events.map((event) => ({ ...event, totalFindings: 0, findings: [] }));
    });

    await expect(parts(page).card).toHaveCount(1);
    await expect(page.getByTestId('review-history-review')).toHaveCount(1);
});

test('a person who cannot act in the thread sees the closed thread without Merge', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-ready', (props) => {
        props.composer.state = 'readonly';
    });

    await expect(parts(page).title).toHaveText('#214 is ready to merge');
    await expect(parts(page).merge).toHaveCount(0);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('a card with many checks grows, and nothing lies over Merge or outside the screen', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-reviewed', (props) => {
            waitsForCi(props);

            for (const holder of [...props.reviews.pullRequests, ...(props.reviews.tabs ?? [])]) {
                (holder as { status: ReviewStatus }).status.blockers = [{ kind: 'checks', name: null }, { kind: 'conflict', name: null }, { kind: 'draft', name: null }, { kind: 'behind', name: null }, { kind: 'teammate', name: 'Bartholomew-Alexander-with-a-very-long-name' }];
            }
        });
        const { card, checks } = parts(page);
        await expect(checks).toHaveCount(6);
        const [box, last] = [await card.boundingBox(), await checks.last().boundingBox()];
        expect(last!.y + last!.height).toBeLessThanOrEqual(box!.y + box!.height);
        expect(last!.x + last!.width).toBeLessThanOrEqual(box!.x + box!.width);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(375);
    });

    test('Merge opens the panel of the pull request', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-ready');
        const { merge } = parts(page);

        await expect(merge).toHaveText('Merge');
        await merge.click();
        await expect(page.getByTestId('phone-pull-request-sheet')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(375);
    });
});
