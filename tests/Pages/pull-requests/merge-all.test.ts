import type { Page } from 'playwright/test';
import { expect, test, type Json, type Yak } from '../support/yak.ts';

/* Merge and "Merge all" over the review bar, on an idea, whose header has no pull request menu. The words of the plan are checked in mergeFlow.test.mjs. */

const idea = 'ideas/thread-with-pull-requests';
const MENU = '/threads/dream012/pull-requests';
const run = (change: Json = {}): Json => ({ id: 97, kind: 'pull-request.merge-all', status: 'pending', message: 'Merging #42', result: null, startedAt: new Date().toISOString(), finishedAt: null, startedBy: { name: 'Jane Cooper', isYou: true }, ...change });
const bar = (page: Page) => page.getByTestId('merge-all-bar');

async function mergeAll(yak: Yak, page: Page): Promise<void> {
    yak.answer('POST', `${MENU}/merge-all`, () => ({ status: 202, json: run() }));
    await bar(page).getByTestId('merge-all-bar-button').click();
    await page.getByTestId('merge-all-button').click();
    await yak.waitForSent('POST', `${MENU}/merge-all`);
}

for (const [name, viewport] of [['a wide screen', { width: 1440, height: 900 }], ['a phone', { width: 390, height: 844 }]] as const) {
    test(`Merge all on ${name} opens the list over the bar and sends every commit in it`, async ({ yak, page }) => {
        await page.setViewportSize(viewport);
        await yak.open(idea);
        await expect(page.getByTestId('merge-all-bar-title')).toHaveText('3 ready to merge');
        await expect(page.getByTestId('merge-all-bar-detail')).toHaveText('#41, #42 and #43');
        await expect(page.getByText('Merge on GitHub')).toHaveCount(0);

        await mergeAll(yak, page);
        expect(Object.keys((await yak.waitForSent('POST', `${MENU}/merge-all`)).body.heads)).toHaveLength(3);
        await expect(page.getByTestId('bar-merge-menu')).toBeInViewport({ ratio: 0.99 });
    });
}

test('Merge on a card opens the same list inside Yak', async ({ yak, page }) => {
    await yak.open(idea);
    await page.getByTestId('review-card-merge').first().click();

    await expect(page.getByTestId('bar-merge-menu').getByTestId('merge-row-41')).toBeVisible();
});

test('one that is not ready stays, and the bar says how many merge', async ({ yak, page }) => {
    await yak.open(idea, ({ reviews }) => {
        reviews.mergeAll = { numbers: [41, 43], openCount: 3 };
    }, undefined, (saved) => {
        saved.answers![MENU].pullRequests[1].mergeAll = { isIncluded: false, waitsFor: null, mergesAfter: [] };
        saved.answers![MENU].pullRequests[1].reviewStatus.blockers = [{ kind: 'teammate', name: 'Priya' }];
    });
    await expect(page.getByTestId('merge-all-bar-title')).toHaveText('2 of 3 ready to merge');
    await page.getByTestId('merge-all-bar-button').click();

    await expect(page.getByTestId('merge-all-button')).toHaveText('Merge #41 and #43');
    await expect(page.getByTestId('merge-all-caption')).toContainText('#42 stays: it needs a review.');
});

test('Merge all shows when Yak reviews none of the pull requests', async ({ yak, page }) => {
    await yak.open(idea, ({ reviews }) => {
        for (const [index, holder] of [...reviews.pullRequests, ...reviews.tabs].entries()) {
            Object.assign(holder.status, { key: index % 2 === 0 ? 'off' : 'skipped', tone: 'idle' });
        }
    });

    await expect(page.getByTestId('merge-all-bar-title')).toHaveText('3 ready to merge');
    await expect(page.getByTestId('review-bar')).toHaveCount(0);
});

test('what needs the person stays below Merge all', async ({ yak, page }) => {
    await yak.open(idea, ({ reviews }) => {
        reviews.mergeAll = { numbers: [41, 43], openCount: 3 };
        for (const holder of [reviews.pullRequests[1], reviews.tabs[1]]) {
            Object.assign(holder.status, { key: 'reviewed', tone: 'you', blockers: [{ kind: 'conflict', name: null }] });
        }
    });

    await expect(bar(page)).toBeVisible();
    await expect(page.getByTestId('review-bar-title')).toHaveText('Merge conflict');
});

test('the bar counts the merges, and says where they stopped and why', async ({ yak, page }) => {
    await yak.open(idea);
    await mergeAll(yak, page);
    yak.answers[MENU].mergeAllRun = run();
    yak.answers[MENU].pullRequests[0].state = 'merged';
    await expect(page.getByTestId('merge-all-bar-title')).toHaveText('Merging #42');
    await expect(page.getByTestId('merge-all-bar-detail')).toHaveText('1 of 3 merged');
    await expect(page.getByTestId('merge-all-bar-button')).toBeDisabled();

    const { rowId, headSha, url } = yak.answers[MENU].pullRequests[1];
    const result = { outcome: 'blocked', rowId, number: 42, method: null, branchDeleted: false, headSha, reason: null, canBypass: false, canMergeAnyway: false, bypassRole: null, url, blockers: [{ kind: 'conflicts', label: 'Merge conflicts', detail: 'With main.', fix: 'ask_yak' }] };
    yak.answers[MENU].mergeAllRun = run({ status: 'done', message: null, result: { outcome: 'stopped', merged: [{ rowId: 1, number: 41, repo: 'acme/app', method: 'squash', branchDeleted: true }], stoppedAt: { rowId, number: 42, repo: 'acme/app', result } } });
    const dialog = page.getByTestId('merge-dialog-blocked');
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('merge-all-bar-title')).toHaveText('Stopped at #42');
    await expect(page.getByTestId('merge-all-bar-detail')).toHaveText('#41 merged. Merge conflicts.');
    await page.getByTestId('merge-all-bar-why').click();
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');

    // Somebody merges it: the bar no longer says that the merge stopped there.
    yak.answers[MENU].pullRequests[1].state = 'merged';
    await page.clock.runFor(10_000);
    await expect(page.getByTestId('merge-all-bar-title')).toHaveText('3 ready to merge');
});

test('the bar goes back to the review once the conflicts that stopped the merge are fixed', async ({ yak, page }) => {
    await yak.open(idea);
    await mergeAll(yak, page);
    const stoppedRow = yak.answers[MENU].pullRequests[0];
    const { rowId, number, headSha, url } = stoppedRow;
    const result = { outcome: 'blocked', rowId, number, method: null, branchDeleted: false, headSha, reason: null, canBypass: false, canMergeAnyway: false, bypassRole: null, url, blockers: [{ kind: 'conflicts', label: 'Merge conflicts', detail: 'With main.', fix: 'ask_yak' }] };
    // The stored facts still say that it can merge when the merge stops.
    yak.answers[MENU].mergeAllRun = run({ status: 'done', message: null, result: { outcome: 'stopped', merged: [], stoppedAt: { rowId, number, repo: 'acme/app', result } } });
    await expect(page.getByTestId('merge-dialog-blocked')).toBeVisible();
    await page.keyboard.press('Escape');
    const mergeable = { hasConflicts: stoppedRow.hasConflicts, mergeableState: stoppedRow.mergeableState, merge: stoppedRow.merge };
    Object.assign(stoppedRow, { hasConflicts: true, mergeableState: 'dirty', merge: { ...stoppedRow.merge, isMergeable: false } });
    const looked = page.waitForResponse((response) => response.url().endsWith(MENU));
    await page.clock.runFor(10_000);
    await looked;
    await expect(page.getByTestId('merge-all-bar-title')).toHaveText(`Stopped at #${number}`);

    Object.assign(stoppedRow, mergeable);
    await page.clock.runFor(10_000);
    await expect(page.getByTestId('merge-all-bar-title')).toHaveText('3 ready to merge');
});

test('a list that does not load says so and loads after another try', async ({ yak, page }) => {
    yak.answer('GET', MENU, { status: 500, json: { message: 'Down' } });
    yak.expectedErrors = /500/;
    await yak.open(idea);
    await page.getByTestId('merge-all-bar-button').click();
    await expect(page.getByTestId('bar-merge-menu')).toContainText('The details could not be loaded.');

    yak.answer('GET', MENU, () => ({ json: yak.answers[MENU] }));
    await page.getByTestId('bar-merge-menu-retry').click();
    await expect(page.getByTestId('merge-all-button')).toBeVisible();
});

test('somebody who can only read the thread sees the count without a button', async ({ yak, page }) => {
    await yak.open(idea, (props) => {
        props.canDrive = false;
    });

    await expect(bar(page)).toBeVisible();
    await expect(page.getByTestId('merge-all-bar-button')).toHaveCount(0);
});
