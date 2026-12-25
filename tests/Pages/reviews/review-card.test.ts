import type { Page } from 'playwright/test';
import type { ReviewStatus } from '@/threads/reviewStatus';
import type { ThreadReviews } from '@/types/reviews';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';

/* Which review is a card and which clip plays is checked in reviewCard.test.mjs. Here: that the clips play, and that the words and Merge never depend on them. */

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
const clipsAskedFor = (yak: Yak): string[] => yak.clips.map((path) => path.replace(/^.*\/(\w+)-[^/]*$/, '$1'));
const parts = (page: Page) => ({ card: page.getByTestId('review-result-card'), title: page.getByTestId('review-card-title'), checks: page.getByTestId('review-card-checks').getByRole('listitem'), merge: page.getByTestId('review-card-merge'), scene: page.getByTestId('review-scene'), ink: page.getByTestId('review-scene-ink') });

test('a reviewed pull request says what is missing, with the ink and no Merge button', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewed', waitsForCi);
    const { title, checks, merge, scene, ink } = parts(page);

    await expect(title).toHaveText('Yak reviewed #214');
    await expect(checks).toHaveText(['Yak: done', 'CI: running', 'Priya: waiting']);
    await expect(ink).toBeVisible();
    await expect(merge).toHaveCount(0);
    await expect(scene).toHaveAttribute('data-playing', '');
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

test('a thread that opens on a ready pull request shows the open gate without a video', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-ready');
    const { title, checks, merge, scene } = parts(page);

    await expect(title).toHaveText('#214 is ready to merge');
    await expect(checks).toHaveText(['Yak: done', 'CI: done', 'Priya: done']);
    await expect(merge).toHaveText('Merge');
    await expect(scene).toHaveAttribute('data-playing', '');
    expect(clipsAskedFor(yak)).toEqual([]);

    await merge.click();
    await expect(page.getByTestId('pull-request-popup')).toBeVisible();
});

test('the gate opens when CI passes, and Merge appears behind it', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewed', waitsForCi);
    const { title, merge, scene, ink } = parts(page);
    await expect(title).toBeVisible();

    turn(yak, 'ready');

    await expect(scene).toHaveAttribute('data-playing', 'gate');
    await expect(title).toHaveText('#214 is ready to merge');
    await expect(merge).toBeVisible();
    await expect(scene).toHaveAttribute('data-playing', '');
    await expect(ink).toBeVisible();
});

test('CI that passes during the stamp waits its turn', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewing', ({ reviews }) => {
        reviews.events = [];
    });
    await expect(page.getByTestId('review-bar-title')).toHaveText('Reviewing');
    const { card, merge, scene, ink } = parts(page);
    await expect(card).toHaveCount(0);

    yak.props.reviews.events = [cleanReview];
    turn(yak, 'reviewed', [{ kind: 'checks_running', name: null }]);
    await expect(scene).toHaveAttribute('data-playing', 'stamp');
    turn(yak, 'ready');

    await expect(parts(page).title).toHaveText('#214 is ready to merge');
    await expect(scene).toHaveAttribute('data-playing', 'stamp');
    await expect(merge).toHaveCount(0);
    await expect(ink).toBeVisible();
    await expect(scene).toHaveAttribute('data-playing', 'gate', { timeout: 8_000 });
    await expect(merge).toBeVisible({ timeout: 8_000 });
});

test('a video that does not load never holds back Merge', async ({ yak, page }) => {
    yak.answer('GET', /\.(webm|mp4)$/, { status: 500, body: '' });
    await yak.open('thread/reviews/state-reviewed', waitsForCi);
    await expect(parts(page).title).toBeVisible();

    turn(yak, 'ready');

    await expect(parts(page).merge).toBeVisible();
    await expect(parts(page).scene).toHaveAttribute('data-playing', '');
});

test('a video that never arrives never holds back Merge', async ({ yak, page }) => {
    await page.route(/\.(webm|mp4)$/, () => undefined);
    await yak.open('thread/reviews/state-reviewed', waitsForCi);
    await expect(parts(page).title).toBeVisible();
    turn(yak, 'ready');
    await expect(parts(page).scene).toHaveAttribute('data-playing', 'gate');
    await expect(parts(page).merge).toBeVisible();
});

test('a browser that refuses to play shows the result', async ({ yak, page }) => {
    await page.addInitScript(() => {
        HTMLMediaElement.prototype.play = () => Promise.reject(new DOMException('No gesture', 'NotAllowedError'));
    });
    await yak.open('thread/reviews/state-reviewed', waitsForCi);
    await expect(parts(page).title).toBeVisible();

    turn(yak, 'ready');

    await expect(parts(page).merge).toBeVisible();
    await expect(parts(page).scene).toHaveAttribute('data-playing', '');
});

test('a gate that closes halfway leaves no half-open picture', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewing', ({ reviews }) => {
        reviews.events = [];
    });
    await expect(page.getByTestId('review-bar-title')).toHaveText('Reviewing');
    yak.props.reviews.events = [cleanReview];
    turn(yak, 'reviewed', [{ kind: 'checks_running', name: null }]);
    const { scene } = parts(page);
    await expect(scene).toHaveAttribute('data-playing', 'stamp');
    await expect(scene).toHaveAttribute('data-playing', '', { timeout: 8_000 });
    turn(yak, 'ready');
    await expect(scene).toHaveAttribute('data-playing', 'gate');
    await expect(scene.locator('video')).not.toHaveClass(/opacity-0/);
    await page.waitForFunction(() => (document.querySelector('[data-testid="review-scene"] video') as HTMLVideoElement).currentTime > 0.5);

    turn(yak, 'reviewed', [{ kind: 'checks_running', name: null }]);

    await expect(scene).toHaveAttribute('data-playing', '');
    await expect(scene.locator('video')).toHaveClass(/opacity-0/);
    await expect(scene.locator('img')).not.toHaveClass(/opacity-0/);
});

test('reduced motion shows the result and loads no video', async ({ yak, page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await yak.open('thread/reviews/state-reviewed', waitsForCi);
    await expect(parts(page).title).toBeVisible();

    turn(yak, 'ready');

    await expect(parts(page).merge).toBeVisible();
    expect(clipsAskedFor(yak)).toEqual([]);
});

test('a pull request that is no longer ready closes the gate and takes Merge away', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-ready');
    await expect(parts(page).merge).toBeVisible();

    turn(yak, 'reviewed', [{ kind: 'checks', name: null }]);

    await expect(parts(page).merge).toHaveCount(0);
    await expect(parts(page).checks).toHaveText(['Yak: done', 'CI: failed', 'Priya: done']);
    await expect(parts(page).scene).toHaveAttribute('data-playing', '');
});

test('a gate that was interrupted opens once, not twice', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-reviewed', waitsForCi);
    const { title, scene, merge } = parts(page);
    await expect(title).toBeVisible();
    turn(yak, 'ready');
    await expect(scene).toHaveAttribute('data-playing', 'gate');
    turn(yak, 'reviewed', [{ kind: 'checks_running', name: null }]);
    await expect(scene).toHaveAttribute('data-playing', '');
    await page.evaluate(() => {
        const starts: string[] = ((window as unknown as { starts: string[] }).starts = []);
        document.querySelector('[data-testid="review-scene"] video')?.addEventListener('playing', () => starts.push('gate'));
    });

    turn(yak, 'ready');

    await expect(merge).toBeVisible();
    await expect(scene).toHaveAttribute('data-playing', '');
    expect(await page.evaluate(() => (window as unknown as { starts: string[] }).starts)).toEqual(['gate']);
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

test('a person who cannot act in the thread sees the open gate without Merge', async ({ yak, page }) => {
    await yak.open('thread/reviews/state-ready', (props) => {
        props.composer.state = 'readonly';
    });

    await expect(parts(page).title).toHaveText('#214 is ready to merge');
    await expect(parts(page).merge).toHaveCount(0);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('Merge fits behind the gate and opens the panel of the pull request', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-ready');
        const { merge } = parts(page);

        await expect(merge).toHaveText('Merge');
        await merge.click();
        await expect(page.getByTestId('phone-pull-request-sheet')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(375);
    });
});
