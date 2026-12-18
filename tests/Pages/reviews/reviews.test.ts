import { expect, test } from '../support/yak.ts';

/* What the server sends is checked in tests/Feature/Threads/ThreadReviews*Test.php, the wording in reviewTab.test.mjs and reviewWords.test.mjs. Here: how the Overview and the conversation show it and where a click goes. */

test.describe('the Reviews group of the Overview', () => {
    test('says in one line per pull request where its review stands, with who said what, and opens the Review tab', async ({ yak, page }) => {
        await yak.open('thread/reviews/deep-running');
        const line = page.getByTestId('review-line-214');

        await expect(line).toContainText('#214 · Deep review running');
        await expect(page.getByTestId('review-teammate-priya-shah')).toContainText('changes requested');
        await expect(page.getByTestId('overview-reviews').getByRole('button', { name: /Address|Retry/ })).toHaveCount(0);
        for (const glyph of [page.getByTestId('thread-header-pr-review'), page.getByTestId('thread-review-glyph-thread01')]) {
            await expect(glyph).toHaveAttribute('data-activity', 'running');
        }

        await line.click();
        await expect(page.getByTestId('review-tab')).toBeVisible();
        await expect(page.getByTestId('review-timeline-deep1')).toHaveAttribute('data-dot', 'run');
    });

    test('shows one line for each of several pull requests', async ({ yak, page }) => {
        await yak.open('thread/reviews/several');

        await expect(page.getByTestId('overview-reviews').getByRole('listitem')).toHaveCount(3);
        await expect(page.getByTestId('review-line-41')).toContainText('Not reviewed yet');
        await expect(page.getByTestId('review-line-77')).toContainText('Yak is reviewing');
        await expect(page.getByTestId('review-line-77')).toHaveAttribute('data-tone', 'info');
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

test('the bar keeps Retry locked until the usage limit resets, and the conversation says why the review stopped', async ({ yak, page }) => {
    await yak.open('thread/reviews/failed-usage-limit', (props) => {
        props.reviews.pullRequests[0].canRequestReview = true;
    });
    const primary = page.getByTestId('review-bar-primary');

    await expect(page.getByTestId('review-bar-status')).toContainText("Round 1 stopped at the usage limit. Yak won't retry on its own.");
    await expect(primary).toBeDisabled();
    await expect(primary).toHaveText('Retry at 11:30 AM');
    await expect(page.getByTestId('review-stopped-line')).toContainText("Yak's review of #214 stopped");

    await page.clock.fastForward('02:05:00');
    await expect(primary).toHaveText('Retry review');
    yak.answer('POST', '/threads/thread01/request-review', { status: 302, headers: { location: '/threads/thread01' } });
    await primary.click();
    await yak.waitForSent('POST', '/threads/thread01/request-review');
});

test('a quick review applies the ticked fixes from the bar', async ({ yak, page }) => {
    await yak.open('thread/reviews/address-quick');

    await expect(page.getByTestId('review-bar-primary')).toHaveText('Apply 3 fixes');
    await page.getByTestId('review-bar-tick-finding:3').getByRole('checkbox').uncheck();
    await page.getByTestId('review-bar-primary').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/reviews/214/apply');
    expect([...sent.body.findings].sort()).toEqual([1, 2]);
    expect(sent.body.repo).toBe('acme/app');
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
