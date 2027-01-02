import { expect, test } from '../support/yak.ts';

test.describe('the CI checks card', () => {
    test('shows a failing check that also fails on the default branch, with the diagnosis', async ({ yak, page }) => {
        await yak.open('thread/cards/ci-failed');
        const card = page.getByTestId('card-ci-checks');

        await expect(card).toHaveAttribute('data-state', 'failed');
        await expect(card).toContainText('CI is red, but not because of this change');
        await expect(page.getByTestId('ci-summary')).toHaveText('1 failed, 2 passed, 1 skipped');
        await expect(card).toContainText('Also fails on main');
        await expect(page.getByTestId('ci-diagnosis')).toContainText('two advisories');
        await expect(page.getByTestId('ci-rerun')).toBeVisible();
        await expect(page.getByTestId('card-stop')).toHaveCount(0);
        await expect(page.getByText('tests / tests')).toBeHidden();

        await page.getByTestId('ci-passed-toggle').click();

        await expect(page.getByText('tests / tests')).toBeVisible();
    });

    test('folds the running checks to one row on a short window, opens them, and remembers it after a reload', async ({ yak, page }) => {
        await yak.open('thread/cards/ci-running');
        const toggle = page.getByTestId('ci-checks-toggle');

        await expect(page.getByTestId('card-ci-checks')).toHaveAttribute('data-state', 'running');
        await expect(page.getByTestId('ci-summary')).toContainText('1 of 3 passed, 2 running');
        await expect(toggle).toHaveAttribute('aria-expanded', 'false');
        await expect(page.locator('#ci-checks-list')).toHaveCount(0);

        await toggle.click();

        await expect(page.getByTestId('ci-check-row')).toHaveCount(2);
        await expect(page.getByTestId('ci-settled-toggle')).toContainText('linter / linter');
        await page.getByTestId('ci-settled-toggle').click();
        await expect(page.getByTestId('ci-check-row')).toHaveCount(3);

        await page.reload();

        await expect(page.getByTestId('ci-checks-toggle')).toHaveAttribute('aria-expanded', 'true');
    });

    test('opens the running checks on a tall window', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 1000 });
        await yak.open('thread/cards/ci-running');

        await expect(page.getByTestId('ci-checks-toggle')).toHaveAttribute('aria-expanded', 'true');
        await expect(page.locator('#ci-checks-list')).toBeVisible();
    });

    test('offers to sync a branch that is behind, and follows the sync in the same row', async ({ yak, page }) => {
        await yak.open('thread/cards/ci-behind');
        const row = page.getByTestId('ci-sync');
        const run = (status: string, rest = {}) => ({ id: 41, kind: 'ci.sync-branch', status, message: null, result: null, startedAt: new Date().toISOString(), finishedAt: null, ...rest });

        await expect(page.getByTestId('ci-subtitle')).toHaveText('It passes on main, which has newer commits than this branch.');
        await expect(row).toContainText('12 commits behind main');
        yak.answer('POST', '/threads/thread01/ci/sync-branch', () => {
            yak.props.actionRuns = { 'ci.sync-branch': run('pending') };
        });
        await page.getByTestId('ci-sync-branch').click();

        await expect(row).toHaveAttribute('data-state', 'syncing');
        await expect(page.getByTestId('ci-sync-branch')).toBeDisabled();
        await expect(page.getByTestId('ci-rerun')).toBeDisabled();

        yak.props.actionRuns = { 'ci.sync-branch': run('done', { finishedAt: new Date().toISOString() }) };
        Object.assign(yak.props.ciChecks.data, { behindBy: 0, isSynced: true });
        yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'synced' });

        await expect(row).toContainText('Synced with main');
        await expect(page.getByTestId('ci-rerun')).toHaveCount(0);
    });

    test('finds the new CI run after a sync without a live event', async ({ yak, page }) => {
        await yak.open('thread/cards/ci-behind', (props) => {
            Object.assign(props.ciChecks!.data!, { behindBy: 0, isSynced: true });
        });
        await expect(page.getByTestId('ci-sync')).toContainText('Synced with main');

        Object.assign(yak.props.ciChecks.data, { state: 'running', isSynced: false });
        await page.clock.runFor(11_000);

        await expect(page.getByTestId('ci-checks-toggle')).toBeVisible();
        await expect(page.getByTestId('ci-sync')).toHaveCount(0);
    });

    test('says that a slow sync is still working', async ({ yak, page }) => {
        await yak.open('thread/cards/ci-behind', (props) => {
            props.actionRuns = { 'ci.sync-branch': { id: 41, kind: 'ci.sync-branch', status: 'pending', message: null, result: null, startedAt: '2026-03-02T09:30:00Z', finishedAt: null } };
        });
        const row = page.getByTestId('ci-sync');

        await expect(row).toContainText('Merging main into this branch');
        await expect(row).not.toContainText('Still working');
        await page.clock.runFor(21_000);

        await expect(row).toContainText('Still working');
    });

    test('hands the conflicts of a sync to Yak, and says why another sync failed', async ({ yak, page }) => {
        const failed = (reason: string, message: string) => ({ 'ci.sync-branch': { id: 41, kind: 'ci.sync-branch', status: 'failed' as const, message, result: { reason }, startedAt: '2026-03-11T09:00:00Z', finishedAt: '2026-03-11T09:00:04Z' } });
        await yak.open('thread/cards/ci-behind', (props) => {
            props.actionRuns = failed('ci_sync_conflict', 'This branch conflicts with main. Nothing changed.');
            props.ciChecks!.data!.conflictFix = { rowId: 7, isUnderWay: false };
        });
        const row = page.getByTestId('ci-sync');

        await expect(row).toContainText('This branch conflicts with main');
        yak.answer('POST', '/threads/thread01/pull-requests/7/fix', () => {
            yak.props.ciChecks.data.conflictFix.isUnderWay = true;

            return { status: 202, json: { ok: true } };
        });
        await page.getByTestId('ci-resolve-conflicts').click();

        await expect(row).toContainText('Yak resolves the conflicts');

        await yak.open('thread/cards/ci-behind', (props) => {
            props.actionRuns = failed('ci_sync_refused', 'GitHub did not answer. Nothing changed.');
        });

        await expect(row).toContainText('GitHub did not answer. Nothing changed.');
        await expect(page.getByTestId('ci-sync-branch')).toHaveText('Try again');
    });
});

test.describe('the connection cards', () => {
    test('makes the thread private from the sensitive connection card, and says who must sign in', async ({ yak, page }) => {
        await yak.open('thread/cards/connections');
        const sensitive = page.getByTestId('card-connection-sensitive');

        await expect(sensitive).toContainText('Analytics holds sensitive data');
        await expect(page.getByTestId('card-connection-sign_in')).toContainText('Priya Shah must sign in to Billing');
        await expect(page.getByTestId('connection-sign-in')).toHaveCount(0);

        yak.answer('POST', '/threads/thread01/connection-requests/1', () => {
            yak.props.connectionRequests = yak.props.connectionRequests.filter(({ id }: { id: number }) => id !== 1);
        });
        await page.getByTestId('connection-allow').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/connection-requests/1')).body).toMatchObject({ allow: true });
        await expect(sensitive).toBeHidden();
        await expect(page.getByTestId('card-connection-sign_in')).toBeVisible();
    });

    test('offers an owner who may not use the connection only the answer that works', async ({ yak, page }) => {
        await yak.open('thread/cards/connections', ({ connectionRequests }) => {
            connectionRequests[0].canAllow = false;
            connectionRequests[0].whoCanAllow = 'You own this thread, but you may not use Analytics. An admin can add you in Settings, Connections.';
        });
        yak.answer('POST', '/threads/thread01/connection-requests/1', () => {
            yak.props.connectionRequests = yak.props.connectionRequests.slice(1);
        });

        await expect(page.getByTestId('connection-who-can-allow')).toHaveText('You own this thread, but you may not use Analytics. An admin can add you in Settings, Connections.');
        await expect(page.getByTestId('connection-allow')).toHaveCount(0);
        await page.getByTestId('connection-decline').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/connection-requests/1')).body).toMatchObject({ allow: false });
        await expect(page.getByTestId('card-connection-sensitive')).toBeHidden();
    });

    test('shows the person who must sign in a button to do it', async ({ yak, page }) => {
        await yak.open('thread/cards/connections', ({ connectionRequests }) => {
            connectionRequests[1].isForViewer = true;
            connectionRequests[1].signInUrl = 'https://auth.example.test/billing';
        });

        await expect(page.getByTestId('card-connection-sign_in')).toContainText('You need to sign in to Billing');
        await expect(page.getByTestId('connection-sign-in')).toHaveText('Sign in to Billing');
    });

    test('asks the person for their GitHub account with the reason and a connect button, and others see the reason alone', async ({ yak, page }) => {
        await yak.open('thread/cards/connections');
        const card = page.getByTestId('card-github-link');

        await expect(card).toContainText('Connect GitHub');
        await expect(card).toContainText('Yak needs your GitHub account to re-run the failed lint job on #412.');
        await expect(page.getByTestId('github-link-connect')).toHaveText('Connect GitHub');
    });

    test('shows another viewer whose account Yak needs and no button', async ({ yak, page }) => {
        await yak.open('thread/cards/connections', ({ connectionRequests }) => {
            connectionRequests[2].isForViewer = false;
            connectionRequests[2].signInUrl = null;
        });

        await expect(page.getByTestId('card-github-link')).toContainText("Yak needs Jane Cooper's GitHub account to re-run the failed lint job on #412.");
        await expect(page.getByTestId('github-link-connect')).toHaveCount(0);
    });
});
