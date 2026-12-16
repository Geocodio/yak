import { expect, test } from '../support/yak.ts';

const forPr = 'pr-reviews/for-pr';
const address = '/pr-reviews/for/acme/widgets/482';
const logOf = (id: string) => `${address}/runs/${id}/log`;
const entry = (id: number, text: string) => ({ id, badge: 'info', text, at: '9:30:00 AM', kind: 'level', error: false, milestone: true, details: [] });

test.describe('the runs of a pull request', () => {
    test('lists the runs newest first, with the failed one open and the older ones closed', async ({ yak, page }) => {
        await yak.open(forPr);

        const order = await page.locator("[data-testid^='review-run-']").evaluateAll((nodes) => nodes.map((node) => (node as HTMLElement).dataset.testid));
        expect(order).toEqual(['review-run-rvwd0004', 'review-run-rvwc0003', 'review-run-rvwb0002', 'review-run-rvwa0001']);
        await expect(page.getByTestId('review-side-panel')).toContainText('4 (1 failed)');
        await expect(page.getByTestId('review-run-rvwc0003')).toContainText('GitHub returned 404 for the pull request diff.');
        await expect(page.getByTestId('review-run-rvwc0003')).toContainText('Re-run this review');
        await expect(page.getByText('The move is consistent.')).toHaveCount(0);
    });

    test('opens the full log of a run', async ({ yak, page }) => {
        await yak.open(forPr);
        yak.answers[logOf('rvwd0004')].entries = [entry(1, 'Reading the newest diff')];

        await page.getByTestId('review-run-rvwd0004').getByTestId('run-full-log').click();

        await expect(page.getByTestId('transcript-overlay').getByText('Reading the newest diff')).toBeVisible();
    });

    test('re-runs a failed run with a post to its re-run address', async ({ yak, page }) => {
        await yak.open(forPr);

        await page.getByTestId('run-rerun').click();

        await yak.waitForSent('POST', `${address}/runs/rvwc0003/rerun`);
    });

    test('expands an older run that the address names, with its findings', async ({ yak, page }) => {
        await yak.open(forPr, undefined, `${address}#run-rvwb0002`);

        await expect(page.getByText('The move is consistent.')).toBeVisible();
        const table = page.getByTestId('findings-table');
        await expect(table).toContainText('Tests');
        await expect(table).toContainText('app/Models/Subscription.php:189');
        await expect(table).toContainText('No test covers a negotiated price.');
        const counts = page.getByTestId('review-run-rvwb0002').getByTestId('findings-counts');
        await expect(counts).toContainText('0 must fix');
        await expect(counts).toContainText('1 should fix');
    });

    test('shows an older run when Show is pressed', async ({ yak, page }) => {
        await yak.open(forPr);

        await page.getByTestId('review-run-rvwb0002').getByTestId('run-show').click();

        await expect(page.getByText('The move is consistent.')).toBeVisible();
        await expect(page.getByTestId('review-run-rvwb0002').getByTestId('run-hide')).toBeVisible();
    });

    test('keeps a long file path inside its card on a narrow screen', async ({ yak, page }) => {
        await yak.open(forPr, undefined, `${address}#run-rvwb0002`);
        await page.setViewportSize({ width: 375, height: 812 });

        const row = page.getByTestId('findings-table').getByText('BillingSummaryTable.tsx:12');
        await expect(row).toBeVisible();
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });

    test('keeps the pull request description closed until it is opened', async ({ yak, page }) => {
        await yak.open(forPr);

        await expect(page.getByTestId('pr-description-toggle')).toBeVisible();
        await expect(page.getByText('This sorts bills by due date.')).toBeHidden();
        await page.getByTestId('pr-description-toggle').click();

        await expect(page.getByTestId('pr-description')).toContainText('This sorts bills by due date.');
    });

    test('has no description block when no run recorded one', async ({ yak, page }) => {
        await yak.open('pr-reviews/for-pr-first-only');

        await expect(page.getByTestId('review-runs')).toBeVisible();
        await expect(page.getByTestId('pr-description')).toHaveCount(0);
    });

    test('offers to review a pull request that has no run', async ({ yak, page }) => {
        await yak.open('pr-reviews/for-pr-empty');

        await expect(page.getByTestId('review-empty')).toContainText('Yak has not reviewed this pull request.');
        await page.getByTestId('review-empty-button').click();

        await yak.waitForSent('POST', '/pr-reviews/for/acme/widgets/483/rerun');
    });
});

test.describe('the full log across runs', () => {
    test('moves between the runs of the pull request', async ({ yak, page }) => {
        await yak.open(forPr, undefined, `${address}#run-rvwb0002`);
        yak.answers[logOf('rvwb0002')].entries = [entry(1, 'Reading the middle diff')];
        yak.answers[logOf('rvwc0003')].entries = [entry(1, 'Reading the diff')];

        await page.getByTestId('review-run-rvwb0002').getByTestId('run-full-log').click();

        await expect(page.getByTestId('transcript-run-line')).toContainText('Run 2 of 4');
        await expect(page.getByTestId('transcript-overlay').getByText('Reading the middle diff')).toBeVisible();
        await page.getByTestId('run-next').click();
        await expect(page.getByTestId('transcript-run-line')).toContainText('Run 3 of 4');
        await expect(page.getByTestId('transcript-overlay').getByText('Reading the diff')).toBeVisible();
        await page.getByTestId('run-next').click();
        await expect(page.getByTestId('transcript-run-line')).toContainText('Run 4 of 4');
        await expect(page.getByTestId('run-next')).toBeDisabled();
    });

    test('does not write a step link into the address of the page', async ({ yak, page }) => {
        await yak.open(forPr, undefined, `${address}#run-rvwb0002`);
        yak.answers[logOf('rvwb0002')].entries = [entry(1, 'Reading the middle diff')];

        await page.getByTestId('review-run-rvwb0002').getByTestId('run-full-log').click();
        await expect(page.getByTestId('transcript-overlay').getByText('Reading the middle diff')).toBeVisible();

        expect(new URL(page.url()).searchParams.has('log')).toBe(false);
    });
});

test.describe('the review graph', () => {
    test('shows a finished deep review and the reasons of the decision on a click', async ({ yak, page }) => {
        await yak.open(forPr);

        await expect(page.getByTestId('review-pipeline')).toBeVisible();
        await expect(page.getByTestId('pipeline-node-prove')).toHaveAttribute('data-state', 'done');
        await expect(page.getByTestId('pipeline-node-prove')).toContainText('5 of 5 proven');
        await expect(page.getByTestId('pipeline-node-run-logic-3')).toBeVisible();
        await expect(page.getByTestId('pipeline-node-specialist-tests')).toBeVisible();
        await expect(page.getByTestId('pipeline-node-specialist-compatibility')).toHaveAttribute('data-state', 'skipped');

        await page.getByTestId('pipeline-node-decision').click();
        await expect(page.getByTestId('pipeline-detail')).toContainText('A deep review runs because');
        await expect(page.getByTestId('pipeline-detail')).toContainText('the change is large (612 lines)');

        await page.getByTestId('pipeline-show-all').click();
        await expect(page.getByTestId('pipeline-node-prove')).toContainText('Refuted');
        await page.getByTestId('pipeline-candidate-3').click();
        await expect(page.getByTestId('pipeline-candidate-3')).toHaveAttribute('aria-pressed', 'true');
        await page.getByTestId('pipeline-show-all').click();
        await expect(page.getByTestId('pipeline-prove-summary')).toHaveAttribute('aria-pressed', 'true');
    });

    test('shows a run with a first review only, and why no deep review ran', async ({ yak, page }) => {
        await yak.open('pr-reviews/for-pr-first-only');

        await expect(page.getByTestId('pipeline-node-decision')).toContainText('Not needed');
        await expect(page.getByTestId('pipeline-node-merge')).toHaveAttribute('data-state', 'skipped');
        const detail = page.getByTestId('pipeline-detail');
        await expect(detail).toContainText('the change is small (38 lines of code, the limit is 400)');
        await expect(detail).toContainText('it touches no risk area');
        await expect(detail).toContainText('the first review found nothing that blocks the merge');
        await expect(detail).toContainText('the first review did not ask for a closer look');
    });

    test('keeps the selected node when the page reloads its data while specialists run', async ({ yak, page }) => {
        await yak.open('pr-reviews/for-pr-specialists');
        await expect(page.getByTestId('pipeline-node-run-logic-3')).toHaveAttribute('aria-pressed', 'true');

        await page.getByTestId('pipeline-node-first').click();
        await expect(page.getByTestId('pipeline-detail')).toContainText('One agent reads the whole change');
        await page.clock.fastForward(6000);
        await expect.poll(() => yak.sentTo('GET', '/pr-reviews/for/acme/widgets/482').length).toBeGreaterThan(0);

        await expect(page.getByTestId('pipeline-node-first')).toHaveAttribute('aria-pressed', 'true');
    });

    test('shows a review that waits for a worker as queued, with no step running', async ({ yak, page }) => {
        await yak.open('pr-reviews/for-pr-first-only', (props) => {
            const run = props.runs[0];
            const stored = run.pipeline!;
            run.status = 'queued';
            run.pipeline = {
                ...stored,
                state: 'queued',
                first: { state: 'waiting', model: null, steps: null, costUsd: null, startedAt: null, finishedAt: null },
                decision: { state: 'waiting', result: null, reasons: [] },
                postFirst: { state: 'waiting', at: null, event: null },
                lead: { ...stored.lead, state: 'waiting', model: null, steps: null, costUsd: null, startedAt: null, finishedAt: null, failure: null },
                specialists: [],
                merge: { state: 'waiting', candidates: null },
                prove: { state: 'waiting', total: null, done: 0, current: null, candidates: [] },
                postDeep: { state: 'waiting', at: null, event: null },
                check: { state: 'skipped', conclusion: null, title: null },
            };
        });

        const pipeline = page.getByTestId('review-pipeline');
        await expect(pipeline).toContainText('Queued.');
        await expect(pipeline).not.toContainText('The first review is running.');
        await expect(page.getByTestId('pipeline-node-first')).toHaveAttribute('data-state', 'waiting');
        await expect(page.getByTestId('pipeline-node-first')).toContainText('Waiting');
    });

    test('says what a held deep review waits for on the lead', async ({ yak, page }) => {
        await yak.open(forPr, (props) => {
            const pipeline = props.runs[0].pipeline!;
            pipeline.lead = { ...pipeline.lead, state: 'waiting', steps: null, costUsd: null, startedAt: null, finishedAt: null, failure: null, held: { account: 'Shared', percent: 86, until: '2026-03-02T13:30:00+00:00' } };
        });

        await page.getByTestId('pipeline-node-lead').click();
        await expect(page.getByTestId('pipeline-detail')).toContainText('Waits for the 5-hour limit of the Shared account (86%). Starts after');
    });

    test('shows no graph for a review stored without pipeline data', async ({ yak, page }) => {
        await yak.open(forPr, (props) => {
            props.runs[0].pipeline = null;
        });

        await expect(page.getByTestId('review-runs')).toBeVisible();
        await expect(page.getByTestId('review-pipeline')).toHaveCount(0);
    });

    test.describe('on a wide screen', () => {
        test.use({ viewport: { width: 1440, height: 1000 } });

        const fits = (page: import('playwright/test').Page) => page.evaluate(() => {
            const scroller = document.querySelector('[data-testid=review-pipeline] [data-pipeline-scroller]') as HTMLElement;

            return scroller.scrollWidth <= scroller.clientWidth;
        });

        test('fits the whole graph in its card with the context panel open', async ({ yak, page }) => {
            await yak.open(forPr);

            await expect(page.getByTestId('pipeline-node-check')).toBeVisible();
            expect((await page.getByTestId('sidebar-panel').boundingBox())?.width).toBeGreaterThan(0);
            await expect.poll(() => fits(page)).toBe(true);
        });

        test('fits the graph when the text renders wider than usual', async ({ yak, page }) => {
            await yak.open(forPr);
            await expect(page.getByTestId('pipeline-node-check')).toBeVisible();

            await page.addStyleTag({ content: '[data-testid=review-pipeline] * { letter-spacing: 0.6px !important; }' });

            await expect.poll(() => fits(page)).toBe(true);
        });
    });
});

test.describe('the review index', () => {
    test('lists the comments with their pull request, file and reactions', async ({ yak, page }) => {
        await yak.open('pr-reviews/index');

        await expect(page.getByRole('link', { name: 'acme/api#7' }).first()).toBeVisible();
        await expect(page.getByText('app/Billing/RefundService.php:41')).toBeVisible();
        await expect(page.getByText('👍 2')).toBeVisible();
        await expect(page.getByTestId('pr-review-tabs').getByRole('tab', { selected: true })).toHaveText('All comments');
    });

    test('shows the reviewers and their reactions on the second tab', async ({ yak, page }) => {
        await yak.open('pr-reviews/by-reviewer');

        await expect(page.getByTestId('pr-review-tabs').getByRole('tab', { selected: true })).toHaveText('By reviewer');
        await expect(page.getByRole('cell', { name: 'sam-lee' })).toBeVisible();
        await expect(page.getByRole('cell', { name: 'priya-shah' })).toBeVisible();
    });

    test('opens the other tab with a request for it', async ({ yak, page }) => {
        await yak.open('pr-reviews/index');
        yak.serve('pr-reviews/by-reviewer');

        await page.getByTestId('tab-by_reviewer').click();

        await expect(page.getByTestId('tab-by_reviewer')).toHaveAttribute('aria-selected', 'true');
        expect(yak.sentTo('GET', '/pr-reviews').at(-1)?.query.tab).toBe('by_reviewer');
    });
});
