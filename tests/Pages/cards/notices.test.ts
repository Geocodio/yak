import { expect, test } from '../support/yak.ts';

const notice = (page: import('playwright/test').Page) => page.getByTestId('thread-notice');

test.describe('the rebuild card', () => {
    test('shows step 3 of 6 with the detail lines while the sandbox is rebuilt', async ({ yak, page }) => {
        await yak.open('thread/cards/rebuilding');

        await expect(notice(page)).toContainText('Rebuilding the sandbox');
        await expect(page.getByTestId('rebuild-step-count')).toHaveText('Step 3 of 6');
        await expect(page.getByTestId('restore-progress')).toContainText('Run .yak/setup.sh');
        await expect(page.getByTestId('restore-progress')).toContainText('Installs what the repository needs to run.');
        await expect(page.getByTestId('restore-progress')).toContainText('added 120 packages');
        await expect(page.getByTestId('thread-status-pill')).toHaveText('Rebuilding');
        await expect(page.getByTestId('environment-status-card')).toContainText('Rebuilding, step 3 of 6');
        await expect(page.getByTestId('environment-status-card')).toContainText('Run .yak/setup.sh.');
    });

    test('shows the failed step with Retry, and Retry resumes the restore', async ({ yak, page }) => {
        await yak.open('thread/cards/rebuild-failed');
        const panel = page.getByTestId('rebuild-failed-panel');

        await expect(notice(page)).toContainText('Rebuilding the sandbox stopped at step 3');
        await expect(panel).toContainText('.yak/setup.sh stopped with exit code 127');
        await expect(page.getByTestId('rebuild-output-tail')).toContainText('composer: not found');
        await expect(page.getByTestId('restore-retry')).toHaveText('Retry from this step');
        await expect(panel).toContainText('Open the script on GitHub');
        await expect(panel).toContainText('Start a new thread from this branch');
        await expect(page.getByTestId('thread-status-pill')).toHaveText('Rebuild failed');
        await expect(page.getByTestId('environment-status-card')).toContainText('Rebuild stopped at step 3');
        await expect(page.getByTestId('sidebar-restore-retry')).toHaveText('Retry from this step');

        await page.getByTestId('restore-retry').click();

        await yak.waitForSent('POST', '/threads/thread01/restore/retry');
    });

    test('links the repository and the branch of the main thread when its sandbox is the one that failed', async ({ yak, page }) => {
        await yak.open('thread/cards/rebuild-failed', ({ notice }) => {
            Object.assign(notice!, { repo: 'acme/main-thread', branch: 'yak/main-thread' });
        });

        await expect(page.getByRole('link', { name: 'Open the script on GitHub' })).toHaveAttribute('href', 'https://github.com/acme/main-thread/blob/yak/main-thread/.yak/setup.sh');
        const newThreadUrl = new URL((await page.getByRole('link', { name: 'Start a new thread from this branch' }).getAttribute('href')) ?? '', 'https://yak.test');
        expect(Object.fromEntries(newThreadUrl.searchParams)).toEqual({ repo: 'acme/main-thread', branch: 'yak/main-thread' });
    });

    test('renders a failed step that has no output tail and no exit code', async ({ yak, page }) => {
        await yak.open('thread/cards/rebuild-failed', ({ notice }) => {
            Object.assign(notice!.restoreSteps[2], { key: 'checkout_branch', label: 'Check out the thread branch', outputTail: [], exitCode: null, error: 'Branch is gone' });
        });

        await expect(page.getByTestId('rebuild-failed-panel')).toContainText('Check out the thread branch stopped');
        await expect(page.getByTestId('rebuild-failed-panel')).toContainText('Branch is gone');
        await expect(page.getByTestId('rebuild-failed-panel')).not.toContainText('exit code');
        await expect(page.getByTestId('restore-retry')).toBeVisible();
    });

    test.describe('on a phone', () => {
        test.use({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });

        test('keeps a failed rebuild in view with its retry', async ({ yak, page }) => {
            await yak.open('thread/cards/rebuild-failed');

            await expect(page.getByTestId('failed-step-strip')).toContainText('Step 3 of 6 failed');
            await expect(page.getByTestId('strip-restore-retry')).toBeVisible();
        });
    });
});

test.describe('the card of a server that does not answer', () => {
    test('says what is lost with a rebuild, and starts it', async ({ yak, page }) => {
        await yak.open('thread/cards/server-unreachable');
        const { lostAt, savedAt } = (yak.props.notice as { server: { lostAt: string; savedAt: string } }).server;
        const clock = (iso: string) => page.evaluate((value) => new Date(value).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }), iso);

        await expect(notice(page)).toContainText('The server of this sandbox does not answer');
        await expect(notice(page)).toContainText(`Yak lost contact with runner-1 at ${await clock(lostAt)}. If it comes back, this thread continues by itself. You can also rebuild the sandbox on another server from the last saved work (${await clock(savedAt)}). Changes after that are lost.`);
        await expect(notice(page).getByRole('button')).toHaveText(['Rebuild on another server']);
        await expect(page.getByTestId('thread-status-pill')).toHaveText('Server does not answer');
        await expect(page.getByTestId('environment-status-card')).toContainText('The server of this sandbox does not answer');

        await page.getByTestId('rebuild-elsewhere').click();
        await yak.waitForSent('POST', '/threads/thread01/rebuild-elsewhere');
    });

    test('says that work which was not pushed is lost when nothing was saved', async ({ yak, page }) => {
        await yak.open('thread/cards/server-unreachable', ({ notice }) => {
            Object.assign((notice as unknown as { server: object }).server, { savedAt: null });
        });

        await expect(notice(page)).toContainText('You can also rebuild the sandbox on another server from the branch as it is on GitHub. Changes that were not pushed are lost.');
    });

    test('shows the step of the rebuild, and no second start', async ({ yak, page }) => {
        await yak.open('thread/cards/server-unreachable-rebuilding');

        await expect(notice(page)).toContainText('Leaving the lost server');
        await expect(page.getByTestId('rebuild-elsewhere')).toBeDisabled();
    });

    test('offers another try after a rebuild that failed', async ({ yak, page }) => {
        await yak.open('thread/cards/server-unreachable-rebuilding', (props) => {
            const runs = props.actionRuns as unknown as Record<string, object>;
            Object.assign(runs['thread.rebuild-elsewhere']!, { status: 'failed', message: 'Yak could not leave the lost server. Try again in a minute.' });
        });

        await expect(page.getByTestId('rebuild-elsewhere-failure')).toHaveText('Yak could not leave the lost server. Try again in a minute.');
        await expect(page.getByTestId('rebuild-elsewhere')).toHaveText('Try again');
        await expect(page.getByTestId('rebuild-elsewhere')).toBeEnabled();
    });

    test('asks the owner before the only copy of unpublished work goes, also on another try', async ({ yak, page }) => {
        const warning = 'This thread has work that is not published. The only copy is on runner-1. If you rebuild, that work is lost.';

        await yak.open('thread/cards/server-unreachable-only-copy');
        await expect(notice(page)).toContainText(`this thread continues by itself. ${warning}`);
        await expect(notice(page)).not.toContainText('You can also rebuild');

        await page.getByTestId('rebuild-elsewhere').click();
        const dialog = page.getByRole('alertdialog', { name: 'Rebuild without the unpublished work?' });
        await expect(dialog).toContainText(warning);
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(dialog).toBeHidden();
        expect(yak.sentTo('POST', '/threads/thread01/rebuild-elsewhere')).toHaveLength(0);

        await page.getByTestId('rebuild-elsewhere').click();
        await dialog.getByRole('button', { name: 'Rebuild and lose the work' }).click();
        const sent = await yak.waitForSent('POST', '/threads/thread01/rebuild-elsewhere');
        expect(sent.body).toEqual({ loses_unpublished_work: true });
    });

    test('asks again before another try', async ({ yak, page }) => {
        await yak.open('thread/cards/server-unreachable-only-copy', (props) => {
            const startedAt = new Date().toISOString();
            Object.assign(props, { actionRuns: { 'thread.rebuild-elsewhere': { id: 1, kind: 'thread.rebuild-elsewhere', status: 'failed', message: 'Yak could not leave the lost server. Try again in a minute.', result: null, startedAt, finishedAt: startedAt } } });
        });

        await page.getByRole('button', { name: 'Try again' }).click();
        await expect(page.getByRole('alertdialog', { name: 'Rebuild without the unpublished work?' })).toBeVisible();
        expect(yak.sentTo('POST', '/threads/thread01/rebuild-elsewhere')).toHaveLength(0);
    });

    test('names the owner to everybody else, without a button', async ({ yak, page }) => {
        await yak.open('thread/cards/server-unreachable-only-copy', ({ notice }) => {
            Object.assign((notice as unknown as { server: object }).server, { onlyOwner: 'Ada' });
        });

        await expect(notice(page)).toContainText('If you rebuild, that work is lost. Only Ada can rebuild it.');
        await expect(notice(page).getByRole('button')).toHaveCount(0);
    });

    test('shows only the text to somebody who may not write in the thread', async ({ yak, page }) => {
        await yak.open('thread/cards/server-unreachable', (props) => {
            Object.assign(props.composer!, { state: 'readonly' });
        });

        await expect(notice(page)).toContainText('Yak lost contact with runner-1');
        await expect(notice(page).getByRole('button')).toHaveCount(0);
    });
});

test.describe('the waiting cards', () => {
    test('shows the account card with its place in line and its limit', async ({ yak, page }) => {
        await yak.open('thread/cards/waiting-for-account');

        await expect(page.getByTestId('waiting-place')).toHaveText('Next in line for the Work account');
        await expect(notice(page)).toContainText('It runs at most 2 turns at once');
        await expect(page.getByTestId('waiting-run-next')).toHaveCount(0);
    });

    test('lists the awake sandboxes, first to free on top, and opens the thread of a row', async ({ yak, page }) => {
        await yak.open('thread/cards/waiting-for-sandbox');
        const rows = page.getByTestId('waiting-row');

        await expect(page.getByTestId('waiting-place')).toHaveText('2nd in line for a sandbox');
        await expect(page.getByTestId('waiting-estimate')).toContainText('The first sandbox frees in about 7 minutes.');
        await expect(page.getByTestId('waiting-count')).toHaveText('2 of 2 sandboxes awake');
        await expect(rows).toHaveCount(2);
        await expect(rows.nth(0)).toContainText('frees in about 7m');
        await expect(rows.nth(1)).toContainText('running for 8m');
        await expect(rows.getByRole('link', { name: 'Update the billing docs' })).toHaveAttribute('href', '/threads/thread03');
        await expect(page.getByTestId('waiting-show-more')).toHaveCount(0);

        // The whole row opens the thread, not only its title.
        await rows.nth(1).getByText('running for 8m').click({ force: true });
        await expect.poll(() => yak.sentTo('GET', '/threads/thread02').length).toBeGreaterThan(0);
    });

    test('shows a thread the viewer cannot open without a link, and unfolds a long list', async ({ yak, page }) => {
        await yak.open('thread/cards/waiting-for-sandbox', ({ notice }) => {
            const waiting = notice!.waiting!;
            const [running] = waiting.slots;
            waiting.awakeCap = 7;
            waiting.slots = Array.from({ length: 7 }, (_, index) => ({ ...running!, threadId: index === 0 ? null : `other${index}`, title: index === 0 ? null : `Thread ${index}`, runningSeconds: 600 - index }));
        });

        await expect(page.getByTestId('waiting-row')).toHaveCount(5);
        await expect(page.getByTestId('waiting-row').first()).toContainText('A thread you cannot open');
        await expect(page.getByTestId('waiting-row').first().getByRole('link')).toHaveCount(0);

        await page.getByRole('button', { name: 'Show 2 more' }).click();
        await expect(page.getByTestId('waiting-row')).toHaveCount(7);
        await page.getByRole('button', { name: 'Show fewer' }).click();
        await expect(page.getByTestId('waiting-row')).toHaveCount(5);
    });

    test('moves the thread to the front with Run next', async ({ yak, page }) => {
        await yak.open('thread/cards/waiting-for-sandbox');
        yak.answer('POST', '/threads/thread01/run-next', () => {
            Object.assign(yak.props.waitingForPlace, { place: 1, isNext: true, canRunNext: false });
        });

        await page.getByTestId('waiting-run-next').click();

        await yak.waitForSent('POST', '/threads/thread01/run-next');
        await expect(page.getByTestId('waiting-place')).toContainText('Next in line');
        await expect(page.getByTestId('waiting-run-next')).toHaveCount(0);
    });

    test('says that Run next failed and lets the person try again', async ({ yak, page }) => {
        await yak.open('thread/cards/waiting-for-sandbox');
        yak.answer('POST', '/threads/thread01/run-next', { status: 500, body: 'Server error' });

        await page.getByTestId('waiting-run-next').click();

        await expect(notice(page).getByRole('alert')).toHaveText('This thread did not move up. Check your connection and try again.');
        await expect(page.getByTestId('waiting-run-next')).toBeEnabled();
    });

    test('keeps the capacity in the folded details of the overview, and shows none without capacity values', async ({ yak, page }) => {
        await yak.open('thread/cards/waiting-for-sandbox');

        await page.getByTestId('overview-fold-summary').click();

        await expect(page.getByTestId('capacity-block')).toContainText('Turns on Work');
        await expect(page.getByTestId('capacity-block')).toContainText('Awake sandboxes');
        await expect(page.getByTestId('capacity-block')).toContainText('Your share');

        await yak.open('thread/working');
        await page.getByTestId('overview-fold-summary').click();

        await expect(page.getByTestId('environment-visibility')).toBeVisible();
        await expect(page.getByTestId('capacity-block')).toHaveCount(0);
    });

    test('shows the share card with the sandboxes of the viewer', async ({ yak, page }) => {
        await yak.open('thread/cards/waiting-for-share');

        await expect(page.getByTestId('waiting-estimate')).toContainText('You use 1 of your 1 sandboxes.');
        await expect(page.getByTestId('waiting-row')).toHaveText(/Update the billing docs.*Yours.*frees in about 8m/);
    });

    test('shows the repository setup notice', async ({ yak, page }) => {
        await yak.open('thread/cards/waiting-for-repository');

        await expect(notice(page)).toContainText('Waiting for repository setup');
        await expect(notice(page)).toContainText('This thread starts by itself as soon as setup finishes');
    });
});

test.describe('the account and limit notices', () => {
    test('shows Replace token to the account owner on a token problem', async ({ yak, page }) => {
        await yak.open('thread/cards/account-invalid');

        await expect(page.locator('[data-testid="thread-notice"][data-kind="account_invalid"]')).toBeVisible();
        await expect(page.getByTestId('thread-replace-token')).toHaveText('Replace token');
        await expect(page.getByTestId('switch-account-add')).toHaveText('Add an account');
    });

    test('shows the reset time, a countdown and a new thread on another account on a usage limit', async ({ yak, page }) => {
        await yak.open('thread/cards/usage-limit');

        await expect(notice(page)).toContainText('Usage limit reached');
        await expect(page.getByTestId('usage-reset')).toContainText(/Resets (\w+ )?at/);
        await expect(page.getByTestId('usage-countdown')).toBeVisible();
        await expect(page.getByTestId('usage-limit-new-thread')).toHaveText('Start a new thread on another account');
        await expect(page.getByTestId('usage-limit-check')).toHaveText('Check again');
        await expect(page.getByTestId('usage-limit-new-thread')).toHaveAttribute('href', /\/threads\/new$/);
        await expect(page.getByTestId('thread-composer').locator('textarea')).toHaveAttribute('placeholder', 'Message Yak');
        await expect(page.locator('body')).not.toContainText('null');
    });

    test('switches a thread at its limit to the suggested account, and shows the wait and a failure', async ({ yak, page }) => {
        await yak.open('thread/cards/usage-limit-switch');
        const suggested = notice(page).getByTestId('switch-account-suggested');
        const target = (yak.props.notice as { accountSwitch: { suggestedId: number } }).accountSwitch.suggestedId;
        yak.answer('PUT', '/threads/thread01/account', () => {
            yak.props.actionRuns = { 'thread.switch-account': { id: 21, kind: 'thread.switch-account', status: 'pending', message: null, result: { accountId: target }, startedAt: '2026-03-02T09:30:01+00:00', finishedAt: null } };
        });

        await expect(suggested).toHaveText('Switch to Side projects and continue');
        await expect(page.getByTestId('usage-limit-new-thread')).toHaveCount(0);
        await suggested.click();

        await expect(suggested).toHaveText('Switching to Side projects…');
        await expect(page.getByTestId('usage-limit-check')).toBeDisabled();
        expect(yak.sentTo('PUT', '/threads/thread01/account')[0].body).toEqual({ claude_account_id: target });

        yak.props.actionRuns = { 'thread.switch-account': { id: 21, kind: 'thread.switch-account', status: 'failed', message: 'This account is at its usage limit too, so the thread stays where it is. Pick another account.', result: { accountId: target }, startedAt: '2026-03-02T09:30:01+00:00', finishedAt: '2026-03-02T09:30:04+00:00' } };
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: 'usage_limit', showKey: 'switch-failed' });

        await expect(notice(page).getByRole('alert')).toContainText('This account is at its usage limit too');
        await expect(suggested).toBeEnabled();
    });

    test('lists what each account has used and lets a person pick only one that can work', async ({ yak, page }) => {
        await yak.open('thread/cards/usage-limit-switch');

        await notice(page).getByTestId('switch-account').click();
        const menu = page.getByTestId('switch-account-menu');

        await expect(menu.getByRole('menuitem', { name: 'Personal' })).toContainText('In use');
        await expect(menu.getByRole('menuitem', { name: 'Side projects' })).toContainText('5-hour 8% used');
        await expect(menu.getByRole('menuitem', { name: 'Yak Acme' })).toContainText('At its limit. Resets');
        await expect(menu.getByRole('menuitem', { name: 'Yak Acme' })).toHaveAttribute('aria-disabled', 'true');
    });

    test('offers to add an account when every other one is at its limit', async ({ yak, page }) => {
        await yak.open('thread/cards/usage-limit-switch', (props) => {
            const { accountSwitch } = props.notice as { accountSwitch: { suggestedId: number | null; options: { name: string }[] } };
            accountSwitch.suggestedId = null;
            accountSwitch.options = accountSwitch.options.filter((option) => option.name !== 'Side projects');
        });

        await expect(notice(page)).toContainText('First back is Yak Acme. Resets');
        await expect(notice(page).getByTestId('switch-account-suggested')).toHaveCount(0);
        await expect(notice(page).getByTestId('switch-account-add')).toHaveText('Add an account');
        await expect(page.getByTestId('usage-limit-check')).toBeEnabled();
    });

    test('shows the push failed notice', async ({ yak, page }) => {
        await yak.open('thread/cards/push-failed');

        await expect(page.locator('[data-testid="thread-notice"][data-kind="push_failed"]')).toBeVisible();
        await expect(notice(page)).toContainText('Commits not pushed to GitHub');
        await expect(notice(page)).toContainText('Yak could not push the latest commits to GitHub');
    });

    test('shows a sandbox deleted without a check for unsaved work, with no push text', async ({ yak, page }) => {
        await yak.open('thread/cards/sandbox-deleted');

        await expect(page.locator('[data-testid="thread-notice"][data-kind="sandbox_deleted"]')).toBeVisible();
        await expect(notice(page)).toContainText('Sandbox deleted without a check');
        await expect(notice(page)).toContainText('its mount path is no longer allowed');
        await expect(notice(page)).not.toContainText('could not push');
    });

    test('shows where conflicting work was saved', async ({ yak, page }) => {
        await yak.open('thread/cards/work-rescued');

        await expect(page.locator('[data-testid="thread-notice"][data-kind="work_rescued"]')).toBeVisible();
        await expect(notice(page)).toContainText('They are saved on yak/fix-yak-wip.');
    });
});

test.describe('the notices with a button', () => {
    test('Continue starts a new turn after a guard stop', async ({ yak, page }) => {
        await yak.open('thread/cards/guard-stop');

        await page.getByTestId('thread-continue').click();

        await yak.waitForSent('POST', '/threads/thread01/continue');
    });

    test('shows a viewer who may only read the guard stop without Continue', async ({ yak, page }) => {
        await yak.open('thread/cards/guard-stop', ({ composer }) => {
            composer.state = 'readonly';
        });

        await expect(notice(page)).toBeVisible();
        await expect(page.getByTestId('thread-continue')).toHaveCount(0);
    });

    test('the Publish button keeps working until the job has published, so nobody presses it twice', async ({ yak, page }) => {
        await yak.open('thread/cards/publish-held');
        yak.answer('POST', '/threads/thread01/pull-request', () => {
            yak.props.actionRuns = { 'pull-request.open': { id: 11, kind: 'pull-request.open', status: 'pending', message: null, result: null, startedAt: '2026-03-02T09:30:01+00:00', finishedAt: null } };
        });

        await page.getByTestId('thread-publish-held').click();
        await yak.waitForSent('POST', '/threads/thread01/pull-request');

        await expect(page.getByTestId('thread-publish-held')).toHaveText('Publishing…');
        await expect(page.getByTestId('thread-publish-held')).toBeDisabled();

        yak.props.actionRuns = { 'pull-request.open': { id: 11, kind: 'pull-request.open', status: 'failed', message: 'Yak could not open the pull request. Try again in a moment.', result: null, startedAt: '2026-03-02T09:30:01+00:00', finishedAt: '2026-03-02T09:30:04+00:00' } };
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'publish-failed' });

        await expect(page.getByLabel('Notifications').getByText('Could not publish the work')).toBeVisible();
        await expect(page.getByTestId('thread-publish-held')).toBeEnabled();
    });

    test('asks the owner once to publish what the sub-threads made, and sends the agreement', async ({ yak, page }) => {
        await yak.open('thread/cards/publish-held');
        await expect(page.locator('[data-testid="thread-notice"][data-kind="publish_held"]')).toContainText('Publish 2 branches to GitHub?');
        yak.answer('POST', '/threads/thread01/pull-request', () => {
            yak.props.notice = null;
        });

        await page.getByTestId('thread-publish-held').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/pull-request')).body).toMatchObject({ acknowledged_private_publish: true });
        await expect(page.locator('[data-testid="thread-notice"][data-kind="publish_held"]')).toBeHidden();
    });
});
