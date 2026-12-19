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
        expect(sent.body).toEqual({ head_sha: HEAD, method: 'squash', tells_only: false });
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
});
