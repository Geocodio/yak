import type { Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';
import { boxOf, expectTouchTarget, phone } from './helpers.ts';

const MENU = '/threads/thread01/pull-requests';
const never = () => new Promise<undefined>(() => {});

/** Opens a saved page after a change to the answer about its pull requests. */
const openWith = (yak: Yak, name: string, edit: (data: any) => void, change?: (props: Yak['props']) => void) => yak.open(name, change as never, undefined, (saved) => edit(saved.answers![MENU]));

for (const [name, viewport] of [['a phone', phone.viewport], ['an upright fold', { width: 669, height: 951 }]] as const) {
    test.describe(`the pull request of a thread on ${name}`, () => {
        test.use({ ...phone, viewport });

        test('merges from the panel, and says so in the row', async ({ yak, page }) => {
            await yak.open('thread/pull-request-menu/one-clean');
            const running = { id: 91, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null };
            yak.answer('POST', `${MENU}/*/merge`, () => {
                yak.answers[MENU].pullRequests[0].actionRuns = { merge: running };

                return { status: 202, json: running };
            });

            await page.getByTestId('phone-pull-request').click();
            const sheet = page.getByTestId('phone-pull-request-sheet');
            await expect(sheet).toContainText('2 of 2 required');
            await expect(page.getByTestId('phone-pull-request-state')).toHaveText('Ready to merge');
            await expect.poll(async () => { const { y, height } = await boxOf(sheet); return Math.round(y + height); }).toBe(viewport.height);
            await expectTouchTarget(sheet.locator('[data-testid="merge-button"], [data-testid="merge-button-method"], [data-testid="merge-button-other"], [data-testid="convert-to-draft"], [data-testid="open-on-github"]'));

            await sheet.getByTestId('merge-button').click();
            expect((await yak.waitForSent('POST', /\/pull-requests\/\d+\/merge$/)).body).toEqual({ head_sha: '418418418418418418418418abcdef01', method: 'squash', keep_open: false });
            await expect(page.getByTestId('merge-running')).toBeVisible();
            await expect(page.getByTestId('phone-pull-request-state')).toHaveText('Merging');
        });
    });
}

test.describe('the panel of a pull request on a phone', () => {
    test.use(phone);

    /** Merges from the panel; the run ends as merged on the next look. */
    async function mergeFromPanel(yak: Yak, page: Page, closesThread: boolean): Promise<void> {
        await yak.open('thread/pull-request-menu/one-clean');
        const row = yak.answers[MENU].pullRequests[0];
        const run = { id: 91, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null };
        yak.answer('POST', `${MENU}/*/merge`, { status: 202, json: run });
        await page.getByTestId('phone-pull-request').click();
        await page.getByTestId('phone-pull-request-sheet').getByTestId('merge-button').click();
        await yak.waitForSent('POST', /\/pull-requests\/\d+\/merge$/);
        row.actionRuns = { merge: { ...run, status: 'done', finishedAt: new Date().toISOString(), startedBy: { name: 'Jane Cooper', isYou: true }, result: { outcome: 'merged', rowId: 1, number: 418, method: 'squash', branchDeleted: true, headSha: null, reason: null, blockers: [], canBypass: false, bypassRole: null, url: row.url, closesThread } } };
        row.state = 'merged';
    }

    test('goes away with the confetti when the thread stays open after the merge', async ({ yak, page }) => {
        await mergeFromPanel(yak, page, false);

        await expect(page.locator('canvas[data-testid="merge-confetti"]')).toHaveCount(1, { timeout: 8_000 });
        await expect(page.getByTestId('phone-pull-request-sheet')).toHaveCount(0);
    });

    test('goes away with the confetti while the next thread still loads', async ({ yak, page }) => {
        await mergeFromPanel(yak, page, true);
        yak.answer('GET', '/', never);

        await expect(page.locator('canvas[data-testid="merge-confetti"]')).toHaveCount(1, { timeout: 8_000 });
        await expect(page.getByTestId('phone-pull-request-sheet')).toHaveCount(0);
    });

    test('goes away with the confetti when the page hears of the merge before its own run ends', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        await page.getByTestId('phone-pull-request').click();
        await expect(page.getByTestId('phone-pull-request-sheet')).toBeVisible();

        yak.props.familyPullRequests[0].state = 'merged';
        yak.props.pullRequest.state = 'merged';
        yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'merged-on-github' });

        await expect(page.locator('canvas[data-testid="merge-confetti"]')).toHaveCount(1, { timeout: 8_000 });
        await expect(page.getByTestId('phone-pull-request-sheet')).toHaveCount(0);
    });

    test('stays when a teammate merges one of several, as the others can still merge', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/several');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        await page.getByTestId('phone-pull-request').click();
        const sheet = page.getByTestId('phone-pull-request-sheet');
        await expect(sheet).toBeVisible();

        yak.props.familyPullRequests.find((link: { number: number }) => link.number === 418)!.state = 'merged';
        yak.answers[MENU].pullRequests[0].state = 'merged';
        yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'merged-on-github' });

        await expect(page.locator('canvas[data-testid="merge-confetti"]')).toHaveCount(1, { timeout: 8_000 });
        await expect(sheet.getByTestId('merge-row-418')).toHaveCount(0);
        // The end of the confetti is well after a sheet that closes with it has gone.
        await expect(page.locator('canvas[data-testid="merge-confetti"]')).toHaveCount(0, { timeout: 15_000 });
        await expect(sheet).toBeVisible();
    });

    test('merges one of several, in the same list as the desktop menu', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/several');
        const row = page.getByTestId('phone-pull-request');
        await expect(row).toContainText('3 pull requests');
        await row.click();

        yak.answer('POST', `${MENU}/*/merge`, { status: 202, json: { id: 91, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null } });
        await page.getByTestId('phone-pull-request-sheet').getByTestId('merge-row-418').click();
        await yak.waitForSent('POST', /\/pull-requests\/\d+\/merge$/);
    });

    test('has the links while it loads, and says when the details do not load', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean');
        yak.answer('GET', MENU, never);
        await page.getByTestId('phone-pull-request').click();
        const sheet = page.getByTestId('phone-pull-request-sheet');
        await expect(sheet.getByTestId('pull-request-menu-loading')).toContainText('Loading #418');
        await expect(sheet.getByTestId('open-on-github')).toBeVisible();

        await yak.open('thread/pull-request-menu/one-clean');
        yak.answer('GET', MENU, { status: 404, body: 'Not Found' });
        await page.getByTestId('phone-pull-request').click();
        await expect(sheet).toContainText('The details could not be loaded.');

        yak.answer('GET', MENU, () => ({ json: yak.answers[MENU] }));
        await sheet.getByTestId('pull-request-menu-retry').click();
        await expect(sheet.getByTestId('merge-button')).toBeVisible();
    });

    test('tells a viewer who can merge, and offers no action that would fail', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/one-clean', (data) => { data.canDrive = false; }, (props) => { props.canDrive = false; });
        await page.getByTestId('phone-pull-request').click();
        const sheet = page.getByTestId('phone-pull-request-sheet');

        await expect(sheet.getByTestId('merge-viewer-note')).toBeVisible();
        for (const action of ['merge-button', 'convert-to-draft', 'record-walkthrough']) {
            await expect(sheet.getByTestId(action)).toHaveCount(0);
        }
    });

    test('sends a person without GitHub to the browser in the app, which cannot connect accounts', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/no-token', (props) => {
            props.isDesktopSession = true;
        });
        await page.getByTestId('phone-pull-request').click();
        await page.getByTestId('merge-button').click();

        await expect(page.getByTestId('merge-dialog-no-token')).toContainText('Open Yak in your browser');
        await expect(page.getByTestId('continue-with-github')).toHaveCount(0);
    });

    test('offers no walkthrough in a closed thread, whose pull request can still merge', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean', (props) => {
            props.thread.status = 'closed';
        });
        await page.getByTestId('phone-pull-request').click();
        const sheet = page.getByTestId('phone-pull-request-sheet');

        await expect(sheet.getByTestId('merge-button')).toBeVisible();
        await expect(sheet.getByTestId('record-walkthrough')).toHaveCount(0);
    });

    test('goes by the page again once the panel is closed, as the details of the panel are no longer fresh', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean');
        const state = page.getByTestId('phone-pull-request-state');
        await page.getByTestId('phone-pull-request').click();
        await expect(state).toHaveText('Ready to merge');

        await page.keyboard.press('Escape');
        await expect(page.getByTestId('phone-pull-request-sheet')).toHaveCount(0);
        await expect(state).toHaveText('Checks failed');
    });

    test('says what a review of one of several waits for', async ({ yak, page }) => {
        const { reviews } = savedPage('thread/reviews/state-questions').props;
        await yak.open('thread/reviews/several', (props) => {
            props.reviews!.pullRequests[1].status = reviews.pullRequests[0].status;
        });

        await expect(page.getByTestId('phone-pull-request')).toContainText('3 pull requests');
        await expect(page.getByTestId('phone-pull-request-state')).toHaveText(/questions? for you$/);
    });

    /** The thread has no pull request of its own; the one of its sub-thread is the only one. */
    async function openOnlyInSubThread(yak: Yak, rows: (row: Record<string, unknown>) => unknown[]): Promise<void> {
        const [reviewed] = savedPage('thread/reviews/state-ready').props.familyPullRequests;
        const { board } = savedPage('thread/families/pull-requests').props;
        const menu = savedPage('thread/pull-request-menu/one-clean').answers![MENU];
        await yak.open('thread/reviews/state-ready', (props) => {
            props.pullRequest = null;
            props.board = { ...board!, rows: [{ ...board!.rows[0], pullRequest: reviewed }] };
        });
        yak.answer('GET', MENU, { json: { ...menu, pullRequests: rows({ ...menu.pullRequests[0], number: 214, url: reviewed.url }) } });
    }

    test('merges the only pull request, one of a sub-thread in another repository, from the Review tab', async ({ yak, page }) => {
        await openOnlyInSubThread(yak, (row) => [row]);
        yak.answer('POST', `${MENU}/*/merge`, { status: 202, json: { id: 91, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null } });
        await expect(page.getByTestId('phone-pull-request')).toContainText('#214');

        await page.getByTestId('thread-phone-tab-review').click();
        await page.getByTestId('review-tab').getByRole('button', { name: 'Merge', exact: true }).first().click();
        const sheet = page.getByTestId('phone-pull-request-sheet');
        await expect(sheet.getByTestId('record-walkthrough')).toHaveCount(0);
        await sheet.getByTestId('merge-button').click();
        await yak.waitForSent('POST', /\/pull-requests\/\d+\/merge$/);
    });

    test('leads to the sub-thread when its pull request merges only there', async ({ yak, page }) => {
        await openOnlyInSubThread(yak, () => []);
        await page.getByTestId('phone-pull-request').click();
        const sheet = page.getByTestId('phone-pull-request-sheet');

        await expect(sheet).toContainText('This pull request belongs to a sub-thread.');
        await expect(sheet.getByTestId('pull-request-menu-loading')).toHaveCount(0);
        await expect(sheet.getByTestId('open-sub-thread')).toHaveAttribute('href', '/threads/cd000001');
    });

    test('has the whole merge control under a list of one, while other work has no pull request yet', async ({ yak, page }) => {
        await yak.open('thread/families/board');
        const [row] = savedPage('thread/pull-request-menu/one-clean').answers![MENU].pullRequests;
        yak.answer('GET', MENU, { json: { ...savedPage('thread/pull-request-menu/one-clean').answers![MENU], pullRequests: [{ ...row, number: 12 }] } });
        await page.getByTestId('phone-pull-request').click();

        await expect(page.getByTestId('pull-requests-heading')).toHaveText('1 pull request');
        await expect(page.getByTestId('merge-row-12')).toHaveCount(0);
        await expect(page.getByTestId('merge-button')).toBeVisible();
        await expect(page.getByTestId('merge-button-other')).toHaveText('Merge and keep open');
    });

    test('leads to the review, whose tab comes into view', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-ready');
        const tab = page.getByTestId('thread-phone-tab-review');
        await expect(tab).not.toBeInViewport({ ratio: 0.97 });

        await page.getByTestId('phone-pull-request').click();
        await page.getByTestId('see-review').click();

        await expect(page.getByTestId('phone-pull-request-sheet')).toHaveCount(0);
        await expect(tab).toHaveAttribute('aria-selected', 'true');
        // The line under the row covers one pixel of a tab.
        await expect(tab).toBeInViewport({ ratio: 0.97 });
    });
});
