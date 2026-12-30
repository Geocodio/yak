import { mkdirSync } from 'node:fs';
import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';

const MENU = '/threads/thread01/pull-requests';
const shots = process.env.PR_SHOTS;

async function shot(page: Page, name: string): Promise<void> {
    if (shots !== undefined) {
        mkdirSync(shots, { recursive: true });
        await new Promise((resolve) => setTimeout(resolve, 450));
        await page.screenshot({ path: `${shots}/${name}.png` });
    }
}

const menuData = (yak: Yak) => yak.answers[MENU];

/** Opens a saved page after the change to the answer of the menu's own request. */
function openWith(yak: Yak, name: string, edit: (data: any) => void): Promise<unknown> {
    return yak.open(name, undefined, undefined, (saved) => {
        const data = saved.answers![MENU];
        edit(data);

        for (const row of data.pullRequests) {
            row.mergeAll = { isIncluded: row.merge.isMergeable, waitsFor: null, mergesAfter: row.mergeAll?.mergesAfter ?? [] };
        }
    });
}

/** The server starts a run: it answers 202 with the run the saved page already holds for that action. */
function answerWith(yak: Yak, path: string, run: () => unknown): void {
    yak.answer('POST', path, () => ({ status: 202, json: run() }));
}

async function openMenu(page: Page, id = 'view-pull-request-menu') {
    await page.getByTestId(id).click();
}

test.describe('one pull request', () => {
    test('shows the facts, the optional failure and the merge button with its method', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean');
        await openMenu(page);
        const popup = page.getByTestId('pull-request-popup');

        await expect(popup).toContainText('Change number 418');
        await expect(popup).toContainText('acme/api · yak/change-418');
        await expect(page.getByTestId('status-checks')).toContainText('2 of 2 required');
        await expect(page.getByTestId('status-optional-coverage')).toContainText('Optional');
        await expect(page.getByTestId('status-approval')).toContainText('ana approved it');
        await expect(page.getByTestId('status-conflicts')).toContainText('No conflicts');
        await expect(page.getByTestId('merge-button')).toContainText('Squash and merge');
        await shot(page, 'menu-one-pr');
        await page.emulateMedia({ colorScheme: 'dark' });
        await shot(page, 'menu-one-pr-dark');
    });

    test('a mouse click opens the menu without a ring on a button, and the keyboard still starts at the first one', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean');
        await expect(page.getByTestId('view-pull-request-menu')).toBeVisible();
        await page.getByTestId('view-pull-request-menu').hover();
        await openMenu(page);
        await expect(page.getByTestId('merge-button')).toBeVisible();
        await expect(page.getByTestId('pull-request-popup')).toBeFocused();

        await page.keyboard.press('Escape');
        await expect(page.getByTestId('pull-request-popup')).toHaveCount(0);
        await page.getByTestId('view-pull-request-menu').press('Enter');
        await expect(page.getByTestId('review-page')).toBeFocused();
    });

    test('lists the methods and says which one the repository turns off', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/one-clean', (data) => {
            data.pullRequests[0].merge.methods[2].isAllowed = false;});
        await openMenu(page);
        await page.getByTestId('merge-button-method').click();

        await expect(page.getByTestId('merge-method-squash')).toBeChecked();
        await expect(page.getByTestId('merge-method-rebase')).toContainText('Off in this repo');
        await expect(page.getByTestId('merge-method-rebase')).toHaveAttribute('aria-disabled', 'true');
        await shot(page, 'menu-method');
    });

    test('a clean merge opens no dialog and sends the commit the person saw', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean');
        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ id: 91, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await openMenu(page);
        await page.getByTestId('merge-button').click();

        const sent = await yak.waitForSent('POST', /\/pull-requests\/\d+\/merge$/);
        expect(sent.body).toEqual({ head_sha: '418418418418418418418418abcdef01', method: 'squash', keep_open: false });
        await expect(page.locator('[data-testid^="merge-dialog"]')).toHaveCount(0);
        await expect(page.getByTestId('merge-running')).toContainText('Merging #418');
    });

    test('nothing left to do: the usual merge says that it closes the thread, and the other button keeps it open', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean');
        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ id: 91, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await openMenu(page);

        await expect(page.getByTestId('after-merge')).toHaveText('Squash and merge also closes this thread. If you keep it open, Yak waits for your message.');
        await expect(page.getByTestId('remaining-work')).toHaveCount(0);
        await page.getByTestId('merge-button-other').click();

        expect((await yak.waitForSent('POST', /\/merge$/)).body).toEqual({ head_sha: '418418418418418418418418abcdef01', method: 'squash', keep_open: true });
    });

    test('more to do: Claude says what, the green button goes on with it, and the other one closes the thread', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/one-clean', (data) => {
            data.afterMerge.remainingWork = 'the settings page and the docs.';
        });
        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ id: 91, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await openMenu(page);

        await expect(page.getByTestId('remaining-work')).toHaveText('Still to do in this thread: the settings page and the docs.');
        await expect(page.getByTestId('merge-button')).toHaveText('Merge and continue');
        await expect(page.getByTestId('continue-after-merge')).toHaveText('Yak starts on this right after the merge.');
        await expect(page.getByTestId('merge-button-other')).toHaveText('Merge and close thread');
        await shot(page, 'menu-more-to-do');
        await page.emulateMedia({ colorScheme: 'dark' });
        await shot(page, 'menu-more-to-do-dark');
        await page.getByTestId('merge-button').click();

        expect((await yak.waitForSent('POST', /\/merge$/)).body).toMatchObject({ keep_open: true });
    });

    test('other work holds the thread open: one button and the reason, and the choice stays with Yak', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/one-clean', (data) => {
            data.afterMerge = { remainingWork: 'the docs', staysOpenBecause: 'A question is waiting for an answer.', otherOpenPullRequests: 0 };
        });
        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ id: 91, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await openMenu(page);

        await expect(page.getByTestId('after-merge')).toHaveText('The thread stays open: a question is waiting for an answer.');
        await expect(page.getByTestId('merge-button-other')).toHaveCount(0);
        await page.getByTestId('merge-button').click();

        expect((await yak.waitForSent('POST', /\/merge$/)).body).toEqual({ head_sha: '418418418418418418418418abcdef01', method: 'squash' });
    });

    test('a draft offers Ready for review, and a ready one offers Convert to draft', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean');
        answerWith(yak, '/threads/thread01/pull-requests/*/draft', () => ({ id: 92, kind: 'pull-request.draft:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await openMenu(page);
        await page.getByTestId('convert-to-draft').click();

        const sent = await yak.waitForSent('POST', /\/pull-requests\/\d+\/draft$/);
        expect(sent.body).toEqual({});
        await expect(page.getByTestId('convert-to-draft')).toContainText('Converting to draft');
    });

    test('Ready for review for a draft sends the ready request', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/one-clean', (data) => {
            data.pullRequests[0].isDraft = true;});
        answerWith(yak, '/threads/thread01/pull-requests/*/ready', () => ({ id: 93, kind: 'pull-request.ready:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await openMenu(page);
        await expect(page.getByTestId('merge-button')).toHaveCount(0);
        await page.getByTestId('ready-for-review').click();

        await yak.waitForSent('POST', /\/pull-requests\/\d+\/ready$/);
    });

    test('a pull request with blockers says how many before it is tried', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-blocked');
        await openMenu(page);

        await expect(page.getByTestId('merge-blocked')).toContainText('Merge… 2 blockers');
        await expect(page.getByTestId('status-conflicts')).toContainText('Merge conflicts');
        await shot(page, 'menu-blocked');
    });

    test('a running merge shows the spinner, whoever started it', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/merge-running');
        await openMenu(page);

        await expect(page.getByTestId('merge-running')).toContainText('Merging #418');
        await expect(page.getByTestId('merge-running')).toBeDisabled();
    });

    test('a merged pull request says who merged it and what happened', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/merged');
        await openMenu(page);

        await expect(page.getByTestId('merged-summary')).toContainText('Merged by you');
        await expect(page.getByTestId('merged-summary')).toContainText('Branch deleted · Thread stays open');
        await expect(page.getByTestId('thread-header-pr-state')).toHaveText('Merged');
        await shot(page, 'menu-merged');
    });

    test('a person without a token gets the Merge as yourself dialog, and Continue keeps the merge for the way back', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/no-token', (data) => {
            data.connectGitHubUrl = '/settings/github/connect?return=%2Fthreads%2Fthread01';
        });
        await openMenu(page);
        await page.getByTestId('merge-button').click();

        await expect(page.getByTestId('merge-dialog-no-token')).toContainText('Merge as yourself');
        await expect(page.getByTestId('merge-dialog-no-token')).toContainText('Then #418 merges.');
        expect(yak.sentTo('POST', /merge$/)).toHaveLength(0);
        await shot(page, 'dialog-no-token');

        await page.route('**/settings/github/connect**', (route) => route.fulfill({ body: 'github' }));
        await page.getByTestId('continue-with-github').click();
        await expect.poll(() => page.evaluate(() => window.sessionStorage.getItem('yak.merge-intent.thread01'))).toContain('"headSha":"418418418418418418418418abcdef01"');
    });

    test('the choice for the thread survives the trip to connect GitHub', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/no-token', (data) => {
            data.connectGitHubUrl = '/settings/github/connect?return=%2Fthreads%2Fthread01';
        });
        await openMenu(page);
        await page.getByTestId('merge-button-other').click();
        await page.route('**/settings/github/connect**', (route) => route.fulfill({ body: 'github' }));
        await page.getByTestId('continue-with-github').click();
        await page.waitForURL('**/settings/github/connect**');

        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ id: 94, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        menuData(yak).hasGitHubToken = true;
        await page.goto('/threads/thread01');

        expect((await yak.waitForSent('POST', /\/merge$/)).body).toMatchObject({ keep_open: true });
    });

    test('after the way back from GitHub the stored merge continues once', async ({ yak, page }) => {
        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ id: 94, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await page.addInitScript(() => window.sessionStorage.setItem('yak.merge-intent.thread01', JSON.stringify({ rowId: 1, headSha: '418418418418418418418418abcdef01', method: 'squash' })));
        await yak.open('thread/pull-request-menu/one-clean');

        const sent = await yak.waitForSent('POST', /\/pull-requests\/\d+\/merge$/);
        expect(sent.body).toEqual({ head_sha: '418418418418418418418418abcdef01', method: 'squash' });
        expect(yak.sentTo('POST', /merge$/)).toHaveLength(1);
        await expect.poll(() => page.evaluate(() => window.sessionStorage.getItem('yak.merge-intent.thread01'))).toBeNull();
    });
});

test.describe('the dialogs of a merge that did not go through', () => {
    /** The page holds the finished run already; the click only has to learn its id. */
    async function mergeAndFinish(yak: Yak, page: Page, name: string, change?: (run: { result: Record<string, unknown> }) => void) {
        await openWith(yak, `thread/pull-request-menu/${name}`, (data) => {
            Object.assign(data.pullRequests[0], { requiredChecks: { passed: 1, total: 2 }, mergeableState: 'behind' });
        });
        const run = menuData(yak).pullRequests[0].actionRuns.merge;
        change?.(run);
        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ ...run, status: 'pending', result: null }));
        await openMenu(page);
        await page.getByTestId(name === 'merge-blocked' ? 'merge-blocked' : 'merge-button').click();
    }

    test('blocked: a card for each blocker, a meter, and a merge button that stays locked', async ({ yak, page }) => {
        await mergeAndFinish(yak, page, 'merge-blocked', () => {
            menuData(yak).pullRequests[0].actionRuns.merge.result.canBypass = false;
        });
        const dialog = page.getByTestId('merge-dialog-blocked');

        await expect(dialog).toContainText("#418 can't merge yet");
        await expect(dialog.getByTestId('blocker-count')).toContainText('0 of 3 cleared');
        await expect(dialog.getByTestId('blocker-failing_check')).toContainText('Required');
        await expect(dialog.getByTestId('blocker-behind')).toContainText('The base branch has new commits.');
        await expect(dialog.getByTestId('merge-when-clear')).toBeDisabled();
        await dialog.getByTestId('blocker-failing_check').hover();
        await expect(dialog.getByTestId('blocker-failing_check').getByTestId('fix-hint')).toContainText('Yak starts a fix in this thread and pushes to #418');
        await shot(page, 'dialog-blocked');
    });

    test('blocked: Ask Yak to fix sends the fix and closes the dialog', async ({ yak, page }) => {
        await mergeAndFinish(yak, page, 'merge-blocked', () => {
            menuData(yak).pullRequests[0].actionRuns.merge.result.canBypass = false;
        });
        yak.answer('POST', '/threads/thread01/pull-requests/*/fix', () => ({ status: 202, json: {} }));
        await page.getByTestId('blocker-failing_check').getByTestId('fix-ask-yak').click();

        await yak.waitForSent('POST', /\/fix$/);
        await expect(page.locator('[data-testid^="merge-dialog"]')).toHaveCount(0);
        await expect(page.getByText('Yak is fixing #418')).toBeVisible();
    });

    test('blocked: a fix that lands clears its card and the meter counts it', async ({ yak, page }) => {
        await mergeAndFinish(yak, page, 'merge-blocked', () => {
            menuData(yak).pullRequests[0].actionRuns.merge.result.canBypass = false;
        });
        const dialog = page.getByTestId('merge-dialog-blocked');
        await expect(dialog.getByTestId('blocker-count')).toContainText('0 of 3 cleared');

        menuData(yak).pullRequests[0].mergeableState = 'blocked';
        await expect(dialog.getByTestId('blocker-count')).toContainText('1 of 3 cleared', { timeout: 8_000 });
        await expect(dialog.getByTestId('blocker-behind')).toContainText('Cleared');
        await expect(dialog.getByTestId('blocker-behind')).toHaveAttribute('data-cleared', 'true');
    });

    test('blocked: Update branch sends the head commit and shows its progress in the card', async ({ yak, page }) => {
        await mergeAndFinish(yak, page, 'merge-blocked', () => {
            menuData(yak).pullRequests[0].actionRuns.merge.result.canBypass = false;
        });
        answerWith(yak, '/threads/thread01/pull-requests/*/update-branch', () => ({ id: 95, kind: 'pull-request.update-branch:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await page.getByTestId('fix-update-branch').click();

        expect((await yak.waitForSent('POST', /\/update-branch$/)).body).toEqual({ head_sha: '418418418418418418418418abcdef01' });
        await expect(page.getByTestId('blocker-running-behind')).toContainText('Updating');
    });

    test('blocked: Merge anyway shows only when Yak alone blocks, and sends force', async ({ yak, page }) => {
        await mergeAndFinish(yak, page, 'merge-blocked', () => {
            Object.assign(menuData(yak).pullRequests[0].actionRuns.merge.result, { canBypass: false, canMergeAnyway: true });
        });
        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ id: 98, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await page.getByTestId('merge-anyway').click();

        expect((await yak.waitForSent('POST', /\/merge$/)).body).toMatchObject({ force: true });
    });

    test('blocked: the dialog says what happens to the thread, and a retry keeps the choice', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/merge-blocked', (data) => {
            Object.assign(data.pullRequests[0].merge, { isMergeable: true });
            Object.assign(data.pullRequests[0].actionRuns.merge.result, { canBypass: false, canMergeAnyway: true });
        });
        const run = menuData(yak).pullRequests[0].actionRuns.merge;
        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ ...run, status: 'pending', result: null }));
        await openMenu(page);
        await page.getByTestId('merge-button-other').click();

        await expect(page.getByTestId('merge-dialog-blocked').getByTestId('after-merge')).toHaveText('The thread stays open after the merge.');
        await page.getByTestId('merge-anyway').click();
        expect((await yak.waitForSent('POST', /\/merge$/, 2)).body).toMatchObject({ force: true, keep_open: true });
    });

    test('blocked: a blocker GitHub did not name offers Try again, which merges again', async ({ yak, page }) => {
        await mergeAndFinish(yak, page, 'merge-blocked', () => {
            Object.assign(menuData(yak).pullRequests[0].actionRuns.merge.result, { canBypass: false, blockers: [{ kind: 'other', label: 'GitHub is still working out the merge state', detail: 'Try again in a moment.', fix: null }] });
        });
        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ id: 99, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await page.getByTestId('blocker-try-again').click();

        expect((await yak.waitForSent('POST', /\/merge$/)).body).toMatchObject({ head_sha: '418418418418418418418418abcdef01' });
    });

    test('blocked: Request review lists the people of the install and sends the ones ticked', async ({ yak, page }) => {
        await mergeAndFinish(yak, page, 'merge-blocked', () => {
            menuData(yak).pullRequests[0].actionRuns.merge.result.canBypass = false;
        });
        answerWith(yak, '/threads/thread01/pull-requests/*/request-review', () => ({ id: 97, kind: 'pull-request.request-review:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await page.getByTestId('fix-request-review').click();

        await expect(page.getByTestId('review-person-ben')).toBeVisible();
        await expect(page.getByTestId('review-person-jane')).toHaveCount(0);
        await shot(page, 'dialog-request-review');
        await page.getByTestId('review-search').fill('ben');
        await expect(page.getByTestId('review-person-ana')).toHaveCount(0);
        await page.getByTestId('review-person-ben').check();
        await page.getByTestId('review-send').click();

        expect((await yak.waitForSent('POST', /\/request-review$/)).body).toEqual({ reviewers: ['ben'] });
    });

    test('bypass: the same cards, a red panel naming the role, and Bypass and merge', async ({ yak, page }) => {
        await mergeAndFinish(yak, page, 'merge-blocked');
        const dialog = page.getByTestId('merge-dialog-bypass');

        await expect(dialog).toContainText('Bypass and merge #418?');
        await expect(dialog.getByTestId('bypass-panel')).toContainText("You're a repository admin on acme/api");
        await expect(dialog.getByTestId('blocker-failing_check')).toBeVisible();
        await shot(page, 'dialog-bypass');

        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ id: 96, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await dialog.getByTestId('bypass-and-merge').click();
        expect((await yak.waitForSent('POST', /\/merge$/, 2)).body).toMatchObject({ bypass: true });
    });

    test('refused: GitHub is quoted, with a link to the pull request', async ({ yak, page }) => {
        await mergeAndFinish(yak, page, 'merge-refused');
        const dialog = page.getByTestId('merge-dialog-refused');

        await expect(dialog).toContainText('GitHub refused the merge');
        await expect(dialog.getByTestId('refused-reason')).toHaveText('Repository rule violations found');
        await expect(dialog.getByRole('link', { name: 'Open on GitHub' })).toHaveAttribute('href', /pull\/418/);
        await shot(page, 'dialog-refused');
    });

    test('head moved: nothing merges and the commit is a click away', async ({ yak, page }) => {
        await mergeAndFinish(yak, page, 'merge-refused', (run) => {
            run.result.outcome = 'head_moved';
            run.result.headSha = 'deadbeef';
        });
        const dialog = page.getByTestId('merge-dialog-head-moved');

        await expect(dialog).toContainText('A new commit landed on #418');
        await expect(dialog).toContainText('Yak merges only what you saw.');
        await expect(dialog.getByTestId('show-commit')).toHaveAttribute('href', /commits\/deadbeef$/);
        await shot(page, 'dialog-head-moved');
    });

    test('a run that came back with needs_token opens the connect dialog', async ({ yak, page }) => {
        await mergeAndFinish(yak, page, 'merge-refused', (run) => {
            run.result.outcome = 'needs_token';
        });

        await expect(page.getByTestId('merge-dialog-no-token')).toBeVisible();
    });
});

test.describe('several pull requests', () => {
    test('lists them in merge order with a Merge each and one merge for the ready ones', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/several', (data) => {
            const [, second, third] = data.pullRequests;
            Object.assign(second, { isDraft: false, optionalFailures: ['Security audit'] });
            second.merge.isMergeable = true;
            Object.assign(third, { isDraft: true, mergeableState: 'clean' });
            third.merge.isMergeable = false;
            data.pullRequests[0].approval.isReviewedByYou = true;
        });
        await page.getByTestId('thread-header-pull-requests').click();

        await expect(page.getByTestId('pull-requests-heading')).toHaveText('3 pull requests');
        await expect(page.getByTestId('pull-request-line-418')).toContainText('You did your self-review');
        await expect(page.getByTestId('merge-row-418')).toHaveText('Merge');
        await expect(page.getByTestId('pull-request-line-419')).toContainText('1 optional failed');
        await expect(page.getByTestId('pull-request-line-420')).toContainText('Draft');
        await expect(page.getByTestId('ready-for-review')).toBeVisible();
        await expect(page.getByTestId('merge-all-button')).toContainText('Merge #418 and #419');
        await expect(page.getByTestId('merge-all-caption')).toHaveText('In order, squash. #420 stays: it is a draft.');
        await shot(page, 'menu-several');
    });

    test('a merged pull request keeps its link to GitHub', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/several', (data) => {
            data.pullRequests[0].state = 'merged';
        });
        await page.getByTestId('thread-header-pull-requests').click();

        await expect(page.getByTestId('pull-request-line-418')).toContainText('Merged');
        await expect(page.getByTestId('row-open-418')).toHaveAttribute('href', /\/pull\/418$/);
    });

    test('the merge for the ready ones sends every head commit and the method', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/several', (data) => {
            data.pullRequests[2].mergeableState = 'clean';
            data.pullRequests[2].merge.isMergeable = true;
            data.pullRequests[1].isDraft = false;
            data.pullRequests[1].merge.isMergeable = true;});
        answerWith(yak, '/threads/thread01/pull-requests/merge-all', () => ({ id: 97, kind: 'pull-request.merge-all', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await page.getByTestId('thread-header-pull-requests').click();
        await expect(page.getByTestId('merge-all-button')).toContainText('Merge all 3');
        await expect(page.getByTestId('after-merge')).toHaveText('Merging them also closes this thread. If you keep it open, Yak waits for your message.');
        await page.getByTestId('merge-all-button').click();

        const sent = await yak.waitForSent('POST', '/threads/thread01/pull-requests/merge-all');
        expect(Object.keys(sent.body.heads)).toHaveLength(3);
        expect(sent.body.method).toBe('squash');
        expect(sent.body.keep_open).toBe(false);
    });

    test('the merge of all goes on when Claude says that more is to do', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/several', (data) => {
            data.afterMerge.remainingWork = 'the settings page';
            for (const row of data.pullRequests) {
                Object.assign(row, { isDraft: false, mergeableState: 'clean' });
                row.merge.isMergeable = true;
            }
        });
        answerWith(yak, '/threads/thread01/pull-requests/merge-all', () => ({ id: 97, kind: 'pull-request.merge-all', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await page.getByTestId('thread-header-pull-requests').click();

        await expect(page.getByTestId('merge-all-button-other')).toHaveText('Merge all 3, close thread');
        await expect(page.getByTestId('merge-all-button')).toHaveText('Merge all 3 and continue');
        await shot(page, 'menu-several-more-to-do');
        await page.getByTestId('merge-all-button').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/pull-requests/merge-all')).body.keep_open).toBe(true);
    });

    test('a merge that leaves another pull request open says that Yak continues after the last one', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/one-clean', (data) => {
            data.afterMerge = { remainingWork: 'the docs', staysOpenBecause: null, otherOpenPullRequests: 1 };
        });
        await openMenu(page);

        await expect(page.getByTestId('after-merge')).toHaveText('The thread stays open: a pull request is still open. Yak continues after the last merge.');
        await expect(page.getByTestId('continue-after-merge')).toHaveCount(0);
    });

    test('the last open pull request of a list has the choice, because its merge can close the thread', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/several', (data) => {
            data.pullRequests[1].state = 'merged';
            data.pullRequests[2].state = 'merged';
        });
        await page.getByTestId('thread-header-pull-requests').click();

        await expect(page.getByTestId('merge-last').getByTestId('merge-button-other')).toHaveText('Merge and keep open');
        await expect(page.getByTestId('merge-row-418')).toHaveCount(0);
        await shot(page, 'menu-last-of-several');
    });

    test('the merge for the ready ones sends only the heads of the pull requests it names', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/several', (data) => {
            data.pullRequests[1].isDraft = false;
            data.pullRequests[1].merge.isMergeable = true;
            data.pullRequests[2].isDraft = true;
            data.pullRequests[2].merge.isMergeable = false;
        });
        answerWith(yak, '/threads/thread01/pull-requests/merge-all', () => ({ id: 97, kind: 'pull-request.merge-all', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await page.getByTestId('thread-header-pull-requests').click();
        await page.getByTestId('merge-all-button').click();

        const sent = await yak.waitForSent('POST', '/threads/thread01/pull-requests/merge-all');
        expect(Object.keys(sent.body.heads)).toHaveLength(2);
    });

    test('merging out of order asks first', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/several', (data) => {
            data.pullRequests[1].isDraft = false;
            data.pullRequests[1].merge.isMergeable = true;});
        await page.getByTestId('thread-header-pull-requests').click();
        await page.getByTestId('merge-row-419').click();

        const dialog = page.getByTestId('merge-dialog-out-of-order');
        await expect(dialog).toContainText('Merge #419 before #418?');
        await expect(dialog.getByTestId('merge-in-order')).toContainText('Merge #418, then #419');
        await expect(dialog.getByTestId('merge-anyway')).toContainText('Merge #419 anyway');
        expect(yak.sentTo('POST', /merge$/)).toHaveLength(0);
        await shot(page, 'dialog-out-of-order');

        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ id: 98, kind: 'pull-request.merge:2', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await dialog.getByTestId('merge-anyway').click();
        expect((await yak.waitForSent('POST', /\/pull-requests\/\d+\/merge$/)).path).toMatch(/\/2\/merge$/);
    });

    test('a merge all that stopped opens the dialog of the pull request it stopped at', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/several', (data) => {
            for (const row of data.pullRequests) {
                Object.assign(row, { isDraft: false, mergeableState: 'clean' });
                row.merge.isMergeable = true;
            }
            const stopped = data.pullRequests[1];
            data.mergeAllRun = {
                id: 97, kind: 'pull-request.merge-all', status: 'done', message: null, startedAt: new Date().toISOString(), finishedAt: new Date().toISOString(),
                result: { outcome: 'stopped', merged: [], stoppedAt: { rowId: stopped.rowId, number: 419, repo: stopped.repo, result: { outcome: 'blocked', rowId: stopped.rowId, number: 419, method: null, branchDeleted: false, headSha: stopped.headSha, reason: null, canBypass: false, bypassRole: null, url: stopped.url, blockers: [{ kind: 'behind', label: 'Branch is behind', detail: 'The base branch has new commits.', fix: 'update_branch' }] } } },
            };
        });
        answerWith(yak, '/threads/thread01/pull-requests/merge-all', () => ({ ...menuData(yak).mergeAllRun, status: 'pending', result: null }));
        await page.getByTestId('thread-header-pull-requests').click();
        await page.getByTestId('merge-all-button').click();

        await expect(page.getByTestId('merge-dialog-blocked')).toContainText("#419 can't merge yet");
    });
});

test.describe('the confetti', () => {
    async function mergeCleanly(yak: Yak, page: Page, closesThread = false) {
        await yak.open('thread/pull-request-menu/one-clean');
        const row = menuData(yak).pullRequests[0];
        answerWith(yak, '/threads/thread01/pull-requests/*/merge', () => ({ id: 99, kind: 'pull-request.merge:1', status: 'pending', message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null }));
        await openMenu(page);
        await page.getByTestId('merge-button').click();
        await yak.waitForSent('POST', /\/merge$/);
        row.actionRuns = { merge: { id: 99, kind: 'pull-request.merge:1', status: 'done', message: null, startedAt: new Date().toISOString(), finishedAt: new Date().toISOString(), startedBy: { name: 'Jane Cooper', isYou: true }, result: { outcome: 'merged', rowId: 1, number: 418, method: 'squash', branchDeleted: true, headSha: null, reason: null, blockers: [], canBypass: false, bypassRole: null, url: row.url, closesThread } } };
        row.state = 'merged';
    }

    test('fires from the merge button when the merge this browser started goes through', async ({ yak, page }) => {
        await mergeCleanly(yak, page);

        await expect(page.locator('canvas[data-testid="merge-confetti"]')).toHaveCount(1, { timeout: 8_000 });
        await page.clock.runFor(350);
        await shot(page, 'confetti');
    });

    test('fills the whole window, not only the corner of the button', async ({ yak, page }) => {
        await mergeCleanly(yak, page);

        const canvas = page.locator('canvas[data-testid="merge-confetti"]');
        await expect(canvas).toHaveCount(1, { timeout: 8_000 });
        const viewport = page.viewportSize();
        expect(await canvas.boundingBox()).toEqual({ x: 0, y: 0, width: viewport?.width, height: viewport?.height });
    });

    test('a merge that closes the thread leaves it at once for the next thread, under the confetti', async ({ yak, page }) => {
        await mergeCleanly(yak, page, true);
        yak.serve('home/start');

        await expect(page).toHaveURL('/', { timeout: 8_000 });
        await expect(page.locator('canvas[data-testid="merge-confetti"]')).toHaveCount(1);
        await expect(page.getByTestId('thread-row-thread01')).toHaveCount(0);
    });

    test('stays away when the system asks for reduced motion', async ({ yak, page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        await mergeCleanly(yak, page);

        await expect(page.getByTestId('merged-summary')).toContainText('Merged by you', { timeout: 8_000 });
        await expect(page.locator('canvas[data-testid="merge-confetti"]')).toHaveCount(0);
    });

    test('names who merged when it was somebody else', async ({ yak, page }) => {
        await openWith(yak, 'thread/pull-request-menu/merged', (data) => {
            const run = data.pullRequests[0].actionRuns.merge;
            run.startedBy = { name: 'Ana Silva', isYou: false };
        });
        await openMenu(page);

        await expect(page.getByTestId('merged-summary')).toContainText('Merged by Ana Silva');
    });

    test('fires when the pull request is merged outside Yak while the page is open', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/one-clean');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        await expect(page.locator('canvas[data-testid="merge-confetti"]')).toHaveCount(0);

        yak.props.familyPullRequests[0].state = 'merged';
        yak.props.pullRequest.state = 'merged';
        yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'merged-on-github' });

        await expect(page.locator('canvas[data-testid="merge-confetti"]')).toHaveCount(1, { timeout: 8_000 });
    });

    test('is not fired for a merge that was already done when the page loaded', async ({ yak, page }) => {
        await yak.open('thread/pull-request-menu/merged');
        await openMenu(page);

        await expect(page.getByTestId('merged-summary')).toBeVisible();
        await expect(page.locator('canvas[data-testid="merge-confetti"]')).toHaveCount(0);
    });
});
