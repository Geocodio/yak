import { expect, savedPage, test } from '../support/yak.ts';

test.describe('the stop card', () => {
    test('says why Yak stopped, and Retry starts it again', async ({ yak, page }) => {
        await yak.open('thread/cards/stopped');
        const card = page.getByTestId('card-stop');

        await expect(card).toContainText('Yak could not finish this change');
        await expect(page.getByTestId('stop-summary')).toHaveText('CI failed twice on the same test.');
        await expect(page.getByTestId('stop-next-step')).toHaveText('Press Retry and Yak will try again.');
        await expect(page.getByTestId('thread-composer').locator('textarea')).toHaveAttribute('placeholder', 'Write a note for Yak…');

        yak.answer('POST', '/threads/thread01/retry', () => {
            yak.props.card = null;
            yak.props.stopped = null;
            yak.props.composer.state = 'working';
        });
        await page.getByTestId('stop-retry').click();

        await yak.waitForSent('POST', '/threads/thread01/retry');
        await expect(card).toBeHidden();
    });

    test('says why the last request failed after the work was done, and Retry goes on', async ({ yak, page }) => {
        await yak.open('thread/cards/later-request-failed');

        await expect(page.getByTestId('stop-summary')).toHaveText('Claude refused the credentials Yak gave this thread, also after Yak restarted it with fresh ones.');
        await expect(page.getByTestId('stop-next-step')).toHaveText('Press Retry and Yak goes on from here, or send a message.');
        await expect(page.getByText('Failed: Claude refused the credentials')).toBeVisible();

        yak.answer('POST', '/threads/thread01/retry', () => {
            yak.props.card = null;
            yak.props.stopped = null;
            yak.props.composer.state = 'working';
        });
        await page.getByTestId('stop-retry').click();

        await yak.waitForSent('POST', '/threads/thread01/retry');
        await expect(page.getByTestId('card-stop')).toBeHidden();
    });

    test('moves to another repository from the stop card and from the header menu', async ({ yak, page }) => {
        await yak.open('thread/cards/stopped');

        await page.getByTestId('stop-move').click();
        await expect(page.getByText('Move to another repository').first()).toBeVisible();
        await page.getByTestId('move-target').click();
        await expect(page.getByText('Move this task to acme/site?')).toBeVisible();
        await page.getByTestId('move-confirm').click();
        expect((await yak.waitForSent('POST', '/threads/thread01/move')).body).toMatchObject({ repo: 'acme/site' });

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-move').click();
        await expect(page.getByTestId('move-target')).toHaveText('acme/site');
    });

    test('shows an expired co-owner request with no Retry button', async ({ yak, page }) => {
        await yak.open('thread/cards/stopped', (props) => {
            props.isExpiredCoOwnerStop = true;
            props.stopped = { ...props.stopped!, summary: 'Nobody decided within 7 days, so Yak did not open the pull request.', nextStep: 'Send a message to continue this work.' };
            props.actions.canRetry = false;
        });

        await expect(page.getByTestId('card-stop')).toContainText('The co-owner request expired');
        await expect(page.getByTestId('stop-summary')).toContainText('Nobody decided within 7 days, so Yak did not open the pull request.');
        await expect(page.getByTestId('stop-next-step')).toHaveText('Send a message to continue this work.');
        await expect(page.getByTestId('stop-retry')).toHaveCount(0);
    });

    test('shows who stopped Yak', async ({ yak, page }) => {
        await yak.open('thread/cards/stopped');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

        yak.append('action', { kind: 'turn.stopped', actor: { id: 2, name: 'Priya Shah', firstName: 'Priya', initials: 'PS', avatarUrl: null, colour: 1 }, forPerson: null, text: null });

        await expect(page.getByTestId('thread-action')).toContainText('Priya stopped Yak');
    });

    test.describe('around a Yak update', () => {
        const retryRun = (status: 'pending' | 'failed', message: string | null = null, result: Record<string, unknown> | null = null, finishedAt: string | null = null) => ({
            'task.retry': { id: 9, kind: 'task.retry', status, message, result, startedAt: new Date().toISOString(), finishedAt },
        });

        test('shows a Retry that waits for the update, and takes it back', async ({ yak, page }) => {
            await yak.open('thread/cards/stopped', (props) => {
                props.yakUpdate = { startedAt: new Date(Date.parse(savedPage('thread/cards/stopped').savedAt) - 12 * 60_000).toISOString() };
                props.actionRuns = retryRun('pending');
            });

            await expect(page.getByTestId('update-strip')).toContainText('Yak is updating');
            await expect(page.getByTestId('update-strip')).toContainText('New work waits until it is back');
            await expect(page.getByTestId('update-strip-started')).toHaveText('Started 12 minutes ago');
            await expect(page.getByTestId('stop-retry')).toBeDisabled();
            await expect(page.getByTestId('stop-retry')).toContainText('Retry queued · starts after the update');

            yak.answer('DELETE', '/threads/thread01/retry', () => {
                yak.props.actionRuns = {};
            });
            await page.getByTestId('stop-cancel-retry').click();

            await yak.waitForSent('DELETE', '/threads/thread01/retry');
            await expect(page.getByTestId('stop-cancel-retry')).toBeHidden();
            await expect(page.getByTestId('stop-retry')).toHaveText('Retry');
        });

        test('shows Retrying while nothing is updating', async ({ yak, page }) => {
            await yak.open('thread/cards/stopped', (props) => {
                props.actionRuns = retryRun('pending');
            });

            await expect(page.getByTestId('update-strip')).toHaveCount(0);
            await expect(page.getByTestId('stop-retry')).toBeDisabled();
            await expect(page.getByTestId('stop-retry')).toContainText('Retrying…');
            await expect(page.getByTestId('stop-cancel-retry')).toBeVisible();
        });

        test('says a Retry did not start and offers Retry again', async ({ yak, page }) => {
            await yak.open('thread/cards/stopped', (props) => {
                props.actionRuns = retryRun('failed', 'Yak stopped hearing from this job. Try again.', null, new Date().toISOString());
            });

            await expect(page.getByTestId('stop-retry-failure')).toHaveText('Retry did not start. Yak stopped hearing from this job.');
            await expect(page.getByTestId('stop-retry-failure')).toHaveAttribute('role', 'alert');
            await expect(page.getByTestId('stop-retry')).toHaveText('Retry again');
            await expect(page.getByTestId('stop-retry')).toBeEnabled();
        });

        test('shows a stale Retry that never finished', async ({ yak, page }) => {
            await yak.open('thread/cards/stopped', (props) => {
                props.stopped = { ...props.stopped!, stoppedAt: new Date(Date.parse(savedPage('thread/cards/stopped').savedAt) - 3_600_000).toISOString() };
                props.actionRuns = retryRun('failed', 'Yak stopped hearing from this job. Try again.');
            });

            await expect(page.getByTestId('stop-retry-failure')).toHaveText('Retry did not start. Yak stopped hearing from this job.');
        });

        test('hides Cancel once the job has started', async ({ yak, page }) => {
            await yak.open('thread/cards/stopped', (props) => {
                props.actionRuns = { 'task.retry': { ...retryRun('pending')['task.retry'], message: 'Checking the pull request on GitHub' } };
            });

            await expect(page.getByTestId('stop-retry')).toBeDisabled();
            await expect(page.getByTestId('stop-cancel-retry')).toHaveCount(0);
        });

        test('ignores a failed Retry from before this stop', async ({ yak, page }) => {
            await yak.open('thread/cards/stopped', (props) => {
                props.stopped = { ...props.stopped!, stoppedAt: new Date(Date.parse(savedPage('thread/cards/stopped').savedAt) - 60_000).toISOString() };
                props.actionRuns = { 'task.retry': { ...retryRun('failed', 'Yak stopped hearing from this job. Try again.')['task.retry'], finishedAt: new Date(Date.parse(savedPage('thread/cards/stopped').savedAt) - 3_600_000).toISOString() } };
            });

            await expect(page.getByTestId('stop-retry-failure')).toHaveCount(0);
            await expect(page.getByTestId('stop-retry')).toHaveText('Retry');
        });

        test('says nothing about a Retry the person took back', async ({ yak, page }) => {
            await yak.open('thread/cards/stopped', (props) => {
                props.actionRuns = retryRun('failed', 'Cancelled before it started.', { reason: 'cancelled' }, new Date().toISOString());
            });

            await expect(page.getByTestId('stop-retry-failure')).toHaveCount(0);
            await expect(page.getByTestId('stop-retry')).toHaveText('Retry');
        });

        test('says Yak restarted before finishing, with Continue', async ({ yak, page }) => {
            await yak.open('thread/cards/stopped', (props) => {
                props.stopped = { ...props.stopped!, summary: 'Your changes are saved on yak/fix-login.', detail: 'A Yak update at 14:05 UTC stopped this run.', nextStep: 'Press Continue and Yak picks up from the saved changes.', isRestartedForUpdate: true };
            });

            await expect(page.getByTestId('card-stop')).toContainText('Yak restarted before finishing');
            await expect(page.getByTestId('stop-summary')).toHaveText('Your changes are saved on yak/fix-login.');
            await expect(page.getByTestId('stop-retry')).toHaveText('Continue');
            await expect(page.getByTestId('card-stop')).toHaveClass(/bg-warn-soft/);
        });
    });

    test('marks a working thread as paused for the update', async ({ yak, page }) => {
        await yak.open('thread/cards/stopped', (props) => {
            props.isPausedForUpdate = true;
            props.hasFailed = false;
            props.stopped = null;
            props.card = null;
            props.composer.state = 'working';
        });

        await expect(page.getByTestId('thread-status-pill')).toHaveText('Paused for update');
    });
});
