import { expect, test, type Yak } from '../support/yak.ts';

const MENU = '/threads/thread01/pull-requests';
const HEAD = '418418418418418418418418abcdef01';

const armed = (overrides: Record<string, unknown> = {}) => ({
    id: 5,
    rowId: 1,
    repo: 'acme/api',
    number: 418,
    url: 'https://github.com/acme/api/pull/418',
    state: 'armed',
    reason: null,
    detail: null,
    method: 'squash',
    methodLabel: 'Squash and merge',
    headSha: HEAD,
    waitsForPush: false,
    source: 'menu',
    armedBy: { id: 1, name: 'Mathias' },
    armedAt: '2026-12-17T10:00:00+00:00',
    resolvedAt: null,
    resolvedBy: null,
    ...overrides,
});

function openWith(yak: Yak, edit: (row: any) => void): Promise<unknown> {
    return yak.open('thread/pull-request-menu/one-clean', undefined, undefined, (saved) => edit(saved.answers![MENU].pullRequests[0]));
}

test.describe('merge when ready', () => {
    test('while checks run, the main button arms the merge and says the method and that it merges', async ({ yak, page }) => {
        await openWith(yak, (row) => {
            row.merge.isMergeable = false;
            row.requiredChecks = { passed: 1, total: 2 };
            row.ci.status = 'running';
        });
        yak.answer('POST', '/threads/thread01/pull-requests/1/armed-merge', () => ({ status: 201, json: armed() }));
        await page.getByTestId('view-pull-request-menu').click();

        await expect(page.getByTestId('arm-button')).toHaveText('Squash and merge when ready');
        await page.getByTestId('arm-button').click();

        const sent = await yak.waitForSent('POST', '/threads/thread01/pull-requests/1/armed-merge');
        expect(sent.body).toEqual({ head_sha: HEAD, method: 'squash', tells_only: false, keep_open: false });
    });

    test('while checks run and more is to do, the main button keeps the thread open, and the other one closes it', async ({ yak, page }) => {
        await openWith(yak, (row) => {
            row.merge.isMergeable = false;
            row.requiredChecks = { passed: 1, total: 2 };
            row.ci.status = 'running';
        });
        yak.answers[MENU].afterMerge.remainingWork = 'the settings page and the docs.';
        yak.answer('POST', '/threads/thread01/pull-requests/1/armed-merge', () => {
            yak.answers[MENU].pullRequests[0].armedMerge = armed({ keepsOpen: true });

            return { status: 201, json: armed({ keepsOpen: true }) };
        });
        await page.getByTestId('view-pull-request-menu').click();

        await expect(page.getByTestId('arm-button')).toHaveText('Merge when ready and continue');
        await expect(page.getByTestId('arm-other')).toHaveText('Merge when ready, close thread');
        await page.getByTestId('arm-button').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/pull-requests/1/armed-merge')).body).toMatchObject({ keep_open: true });
        await expect(page.getByTestId('armed-merge-body')).toContainText('The thread stays open.');
    });

    test('while checks run, an open pull request of a sub-thread takes the choice away, as it does for a merge now', async ({ yak, page }) => {
        await openWith(yak, (row) => {
            row.merge.isMergeable = false;
            row.requiredChecks = { passed: 1, total: 2 };
            row.ci.status = 'running';
        });
        yak.answers[MENU].afterMerge = { remainingWork: null, staysOpenBecause: 'A pull request is still open.', otherOpenPullRequests: 1 };
        yak.answer('POST', '/threads/thread01/pull-requests/1/armed-merge', () => ({ status: 201, json: armed() }));
        await page.getByTestId('view-pull-request-menu').click();

        await expect(page.getByTestId('arm-button')).toHaveText('Squash and merge when ready');
        await expect(page.getByTestId('arm-other')).toHaveCount(0);
        await expect(page.getByTestId('after-merge')).toHaveCount(0);
        await page.getByTestId('arm-button').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/pull-requests/1/armed-merge')).body).toEqual({ head_sha: HEAD, method: 'squash', tells_only: false });
    });

    test('while Yak works on the review, merging now offers both ways', async ({ yak, page }) => {
        await openWith(yak, (row) => {
            row.reviewStatus = { ...row.reviewStatus, tone: 'work' };
        });
        yak.answer('POST', '/threads/thread01/pull-requests/*/merge', { status: 202, json: { id: 91, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null } });
        await page.getByTestId('view-pull-request-menu').click();

        await expect(page.getByTestId('arm-button')).toHaveText('Tell me when ready');
        await expect(page.getByTestId('merge-now')).toHaveText('Merge now, close thread');
        await page.getByTestId('merge-now-other').click();
        expect((await yak.waitForSent('POST', /\/merge$/)).body).toMatchObject({ keep_open: true });
    });

    test('conflicts come before "Tell me when ready" while Yak works on the review', async ({ yak, page }) => {
        await openWith(yak, (row) => {
            row.reviewStatus = { ...row.reviewStatus, tone: 'work' };
            row.hasConflicts = true;
            row.merge.isMergeable = false;
        });
        await page.getByTestId('view-pull-request-menu').click();
        await expect(page.getByTestId('merge-blocked')).toBeVisible();
        await expect(page.getByTestId('arm-button')).toHaveCount(0);
    });

    test('a pull request that can merge now offers it in the method menu', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean');
        await page.getByTestId('view-pull-request-menu').click();
        await page.getByTestId('merge-button-method').click();

        await expect(page.getByTestId('merge-button-arm')).toContainText('Squash and merge when ready');
        await expect(page.getByTestId('merge-button-arm')).toContainText('Waits for green, then merges as you');
    });

    test('an armed merge shows who armed it, the commit, and Cancel', async ({ yak, page }) => {
        await openWith(yak, (row) => {
            row.armedMerge = armed();
        });
        await page.getByTestId('view-pull-request-menu').click();

        await expect(page.getByTestId('armed-merge')).toContainText('Squash and merge when ready: #418');
        await expect(page.getByTestId('armed-merge-body')).toHaveText('Armed by Mathias · commit 4184184. Merges as Mathias once the checks pass.');
        await expect(page.getByTestId('armed-merge-cancel')).toBeVisible();
        await expect(page.getByTestId('armed-merge-now')).toBeVisible();
    });

    test('a paused merge quotes what came in and Merge anyway arms the same commit again', async ({ yak, page }) => {
        await openWith(yak, (row) => {
            row.armedMerge = armed({ state: 'paused', reason: 'comment', detail: { author: 'sam', excerpt: 'Does this keep the bot refusal?', url: null, reviewState: null, count: 1 } });
        });
        yak.answer('POST', '/threads/thread01/pull-requests/1/armed-merge', () => ({ status: 201, json: armed() }));
        await page.getByTestId('view-pull-request-menu').click();

        await expect(page.getByTestId('armed-merge')).toContainText('Merge of #418 paused');
        await expect(page.getByTestId('armed-merge-quote')).toContainText('Does this keep the bot refusal?');
        await expect(page.getByTestId('armed-merge-address')).toHaveText('Ask Yak to address it');
        await page.getByTestId('armed-merge-merge_anyway').click();

        const sent = await yak.waitForSent('POST', '/threads/thread01/pull-requests/1/armed-merge');
        expect(sent.body).toEqual({ head_sha: HEAD, method: 'squash', tells_only: false });
    });

    test('Merge anyway and Merge now keep the choice that the person made for the thread', async ({ yak, page }) => {
        await openWith(yak, (row) => {
            row.armedMerge = armed({ keepsOpen: true, state: 'paused', reason: 'comment', detail: { author: 'sam', excerpt: 'Wait', url: null, reviewState: null, count: 1 } });
        });
        yak.answer('POST', '/threads/thread01/pull-requests/1/armed-merge', () => {
            yak.answers[MENU].pullRequests[0].armedMerge = armed({ keepsOpen: true });

            return { status: 201, json: armed({ keepsOpen: true }) };
        });
        yak.answer('POST', '/threads/thread01/pull-requests/1/merge', { status: 202, json: { id: 91, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null } });
        await page.getByTestId('view-pull-request-menu').click();

        await page.getByTestId('armed-merge-merge_anyway').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/pull-requests/1/armed-merge')).body).toMatchObject({ keep_open: true });

        await page.getByTestId('armed-merge-now').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/pull-requests/1/merge')).body).toMatchObject({ keep_open: true });
    });

    test('Merge now out of order keeps the choice for every pull request that it merges, also the last one', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean', undefined, undefined, (saved) => {
            const rows = saved.answers![MENU].pullRequests;
            rows[0].armedMerge = armed({ keepsOpen: true });
            rows[0].merge.position = 2;
            rows[0].mergeAll.mergesAfter = [2];
            rows.unshift({ ...structuredClone(rows[0]), rowId: 2, number: 417, armedMerge: null, merge: { ...rows[0].merge, position: 1 } });
        });
        const menu = yak.answers[MENU];
        yak.answer('POST', '/threads/thread01/pull-requests/2/merge', () => {
            const run = { id: 92, kind: 'pull-request.merge:2', status: 'done', message: null, startedAt: new Date().toISOString(), finishedAt: new Date().toISOString(), startedBy: { name: 'Jane Cooper', isYou: true }, result: { outcome: 'merged', rowId: 2, number: 417, method: 'squash', branchDeleted: true, headSha: null, reason: null, blockers: [], canBypass: false, canMergeAnyway: false, bypassRole: null, url: null, closesThread: false } };
            Object.assign(menu.pullRequests[0], { state: 'merged', actionRuns: { merge: run } });

            return { status: 202, json: { ...run, status: 'pending', result: null } };
        });
        yak.answer('POST', '/threads/thread01/pull-requests/1/merge', { status: 202, json: { id: 93, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null } });
        await page.getByTestId('view-pull-request-menu').click();
        await page.getByTestId('armed-merge-now').click();

        await expect(page.getByTestId('merge-in-order')).toHaveText('Merge #417, then #418');
        await page.getByTestId('merge-in-order').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/pull-requests/2/merge')).body).toMatchObject({ keep_open: true });
        expect((await yak.waitForSent('POST', '/threads/thread01/pull-requests/1/merge')).body).toMatchObject({ keep_open: true });
    });

    test('a held merge asks to fix it first, and the card in the thread follows each change live', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean');
        yak.answer('POST', '/threads/thread01/pull-requests/1/armed-merge/address', () => ({ status: 201, json: armed({ id: 6, headSha: null, waitsForPush: true }) }));

        yak.append('armed_merge', armed({ state: 'held', reason: 'check_failed', detail: { checks: ['tests (8.5)'] } }));
        const card = page.getByTestId('armed-merge-card');
        await expect(card).toContainText('Holding the merge of #418: a check failed');
        await expect(card).toContainText('tests (8.5) failed on 4184184. Address it before Yak merges?');
        await card.getByTestId('armed-merge-address').click();
        await yak.waitForSent('POST', '/threads/thread01/pull-requests/1/armed-merge/address');

        yak.append('armed_merge', armed({ state: 'merged', reason: 'merged', detail: { sha: HEAD, branchDeleted: true } }));
        await expect(card).toContainText('Merged #418 as Mathias');
        await expect(card.getByRole('button')).toHaveCount(0);
    });

    test('the card of a pull request outside the thread names its repository, and merges anyway or cancels without a row', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean');
        const outside = (overrides: Record<string, unknown>) => armed({ rowId: 0, repo: 'acme/web', number: 42, isOutside: true, ...overrides });
        yak.answer('POST', '/threads/thread01/armed-merges/5/again', () => ({ status: 201, json: outside({ id: 6 }) }));
        yak.answer('DELETE', '/threads/thread01/armed-merges/5', () => ({ status: 200, json: outside({ state: 'cancelled', reason: 'by_person' }) }));

        yak.append('armed_merge', outside({ state: 'paused', reason: 'comment', detail: { author: 'sam', excerpt: 'Wait', url: null, reviewState: null, count: 1 } }));
        const card = page.getByTestId('armed-merge-card');
        await expect(card).toContainText('Merge of acme/web#42 paused');
        await expect(card.getByTestId('armed-merge-address')).toHaveCount(0);
        await card.getByTestId('armed-merge-merge_anyway').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/armed-merges/5/again')).body).toEqual({ head_sha: HEAD });

        await card.getByTestId('armed-merge-cancel').click();
        await yak.waitForSent('DELETE', '/threads/thread01/armed-merges/5');
    });
});
