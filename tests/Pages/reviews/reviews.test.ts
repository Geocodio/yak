import { expect, test } from '../support/yak.ts';

/* What the server sends is checked in tests/Feature/Threads/ThreadReviews*Test.php, the wording in reviewTab.test.mjs and reviewWords.test.mjs. Here: how the Overview and the conversation show it and where a click goes. */

test.describe('the Reviews group of the Overview', () => {
    test('says in one line per pull request where its review stands, with who said what, and opens the Review tab', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-running');
        const line = page.getByTestId('review-line-214');

        await expect(line).toContainText('#214 · Reviewing');
        await expect(page.getByTestId('review-teammate-priya-shah')).toContainText('changes requested');
        await expect(page.getByTestId('overview-reviews').getByRole('button', { name: /Address|Retry/ })).toHaveCount(0);
        await expect(page.getByTestId('thread-header-pr-review')).toHaveText('Reviewing');
        await expect(page.getByTestId('thread-review-glyph-thread01')).toHaveAttribute('data-activity', 'running');

        await line.click();
        await expect(page.getByTestId('review-tab')).toBeVisible();
        await expect(page.getByTestId('review-status-title')).toHaveText('Reviewing');
    });

    test('shows one line for each of several pull requests', async ({ yak, page }) => {
        await yak.open('thread/reviews/several');

        await expect(page.getByTestId('overview-reviews').getByRole('listitem')).toHaveCount(3);
        await expect(page.getByTestId('review-line-41')).toContainText('Not reviewed');
        await expect(page.getByTestId('review-line-77')).toContainText('Reviewing');
        await expect(page.getByTestId('review-line-77')).toHaveAttribute('data-tone', 'work');
    });

    test('shows skeleton rows until the reviews arrive, and says reviews start once a pull request opens', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card', (props) => {
            delete (props as { reviews?: unknown }).reviews;
        });
        await expect(page.getByTestId('reviews-loading')).toBeVisible();

        await yak.open('thread/reviews/result-card', (props) => {
            props.reviews = { pullRequests: [], events: [] };
            props.thread.pullRequestOpening = { state: 'opening', error: null, at: null };
        });
        await expect(page.getByTestId('reviews-empty')).toHaveText('Reviews start when Yak opens a pull request.');
    });
});

test('the conversation says why a review stopped', async ({ yak, page }) => {
    await yak.open('thread/reviews/failed-usage-limit');
    await expect(page.getByTestId('review-stopped-line')).toContainText("Yak's review of #214 stopped");
});

test.describe('the review history in the conversation', () => {
    test('is one line per event that opens the Review tab on its round, and rates a finding there', async ({ yak, page }) => {
        await yak.open('thread/reviews/result-card');
        const row = page.getByTestId('review-history-review');

        await expect(row).toContainText('Yak reviewed #214 · Changes needed');
        await expect(page.getByTestId('review-result-card')).toHaveCount(0);
        await row.getByTestId('review-history-review-open').click();
        await expect(page.getByTestId('review-round-r1')).toContainText('Round 1 · Fast review');

        await page.getByTestId('review-round-item-finding:1').click();
        await page.getByTestId('finding-rating-up-1').click();
        expect((await yak.waitForSent('POST', '/review-findings/1/rating')).body).toMatchObject({ value: 'up' });
    });
});

test('a follow-up says which round it checked and what it found, and its deep review the same', async ({ yak, page }) => {
    await yak.open('thread/reviews/result-card', ({ reviews }) => {
        const [first] = reviews.events;
        reviews.events = [
            { ...first, findings: [] },
            { ...first, key: 'second', at: '2026-03-02T09:20:00+00:00', round: 2, isFollowUp: true, confirmed: 13, totalFindings: 0, mustFix: 0, findings: [] },
            { ...first, key: 'deep', kind: 'deep_finished', at: '2026-03-02T09:25:00+00:00', round: 2, isFollowUp: true, totalFindings: 8, mustFix: 1, added: 8, findings: [] },
        ];
    });

    await expect(page.getByTestId('review-history-review').filter({ hasText: 'Round 1 checked' })).toContainText('Round 1 checked · 13 confirmed, nothing new');
    await expect(page.getByTestId('review-history-deep')).toContainText('Deep review · 8 new, 1 must fix');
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

test.describe('the review status in the header', () => {
    for (const name of ['state-paused', 'deep-failed', 'several'] as const) {
        test(`takes the room of the names of the views, not a second row: ${name}`, async ({ yak, page }) => {
            await page.setViewportSize({ width: 1440, height: 800 });
            await yak.open(`thread/reviews/${name}`);
            const files = page.getByTestId('thread-dock-toggle-files');

            for (const width of [1385, 1440]) {
                await page.setViewportSize({ width, height: 800 });
                await expect.poll(async () => ((await files.boundingBox())?.y ?? 0) - ((await page.getByTestId('thread-title').boundingBox())?.y ?? 0)).toBeLessThan(24);
                await expect(files.getByText('Files')).toBeHidden();
            }

            await page.setViewportSize({ width: 1600, height: 800 });
            await expect(files.getByText('Files')).toBeVisible();
        });
    }

    test('leaves the names of the views where the review says little', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1440, height: 800 });
        await yak.open('thread/reviews/state-reviewed');
        await expect(page.getByTestId('thread-dock-toggle-files').getByText('Files')).toBeVisible();
    });
});
