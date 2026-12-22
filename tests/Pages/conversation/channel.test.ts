import { expect, test } from '../support/yak.ts';

test.describe('a thread that came from a channel', () => {
    test('shows where it came from and what its run reached', async ({ yak, page }) => {
        await yak.open('thread/conversation/channel');

        await expect(page.getByTestId('thread-source-link')).toContainText('Linear ENG-42');
        await expect(page.getByTestId('thread-source-link')).toHaveAttribute('href', 'https://linear.example.test/acme/issue/ENG-42');
        await expect(page.getByTestId('thread-message-via')).toContainText('via');
        await expect(page.getByTestId('thread-message-via')).toContainText('Linear ENG-42');
        await expect(page.getByTestId('milestone-row')).toContainText('Pushed yak/LINEAR-ENG-42');
        await expect(page.getByTestId('milestone-row')).toContainText('CI passed');
        await expect(page.getByTestId('milestone-row')).toContainText('Pull request #1205');
        await expect(page.getByTestId('milestone-review-pull-request')).toContainText('Review PR #1205');
        await expect(page.getByTestId('thread-composer-hint')).toContainText('Replies here and in the Linear issue land in this thread.');
        await expect(page.getByTestId('request-source').getByRole('link')).toHaveAttribute('href', 'https://linear.example.test/acme/issue/ENG-42');
        await expect(page.getByTestId('overview-source')).toContainText('Sam Lee');

        await page.getByTestId('overview-fold-summary').click();

        await expect(page.getByTestId('overview-run-details')).toContainText('1 run');
    });

    test('shows the GitHub issue it came from', async ({ yak, page }) => {
        await yak.open('thread/conversation/github-issue');

        await expect(page.getByTestId('thread-source-link')).toContainText('GitHub #12');
        await expect(page.getByTestId('thread-source-link')).toHaveAttribute('href', 'https://github.com/acme/app/issues/12');
        await expect(page.getByTestId('channel-card-github')).toContainText('#12 CSV export stops');
        await expect(page.getByTestId('channel-card-link')).toHaveAttribute('href', 'https://github.com/acme/app/issues/12#issuecomment-42');
        await expect(page.getByTestId('thread-composer-hint')).toContainText('Replies here and /yak comments on the issue land in this thread.');
    });

    test('opens the full log of the run, with no picker for a single run', async ({ yak, page }) => {
        await yak.open('thread/conversation/channel');

        await page.getByTestId('run-log-button').click();

        await expect(page.getByTestId('transcript-overlay')).toContainText('git rm app/Importer.php');
        await expect(page.getByTestId('run-picker')).toHaveCount(0);
        await expect(page.getByTestId('attempt-1')).toHaveCount(0);
    });

    test('says so when the log has no steps', async ({ yak, page }) => {
        await yak.open('thread/conversation/channel');
        yak.answer('GET', '/threads/thread01/runs/*/log', { json: { entries: [], nextCursor: null } });

        await page.getByTestId('run-log-button').click();

        await expect(page.getByTestId('transcript-empty')).toContainText('This run has no recorded steps.');
    });

    test('says the log could not be loaded, and offers Retry', async ({ yak, page }) => {
        // A thread that was read folds the steps of its turn, and the button with them.
        await yak.open('thread/conversation/channel', (props) => {
            props.lastReadSequence = 4;
        });
        yak.answer('GET', '/threads/thread01/runs/*/log', { status: 404, json: {} });

        await page.getByTestId('thread-steps-toggle').click();
        await page.getByTestId('run-log-button').click();

        await expect(page.getByTestId('transcript-error')).toContainText('The log could not be loaded.');
        await expect(page.getByTestId('transcript-retry')).toBeVisible();
    });

    test('opens the full log at the entry the address names', async ({ yak, page }) => {
        await yak.open('thread/conversation/channel-log');

        await expect(page.getByTestId('transcript-overlay')).toBeVisible();
        await expect(page.getByTestId('log-entry-open')).toContainText('I removed the importer.');
    });

    test('opens no log when the server found no entry for the address', async ({ yak, page }) => {
        await yak.open('thread/conversation/channel-log', (props) => {
            props.openLog = null;
        }, '/threads/thread01?log=999');

        await expect(page.getByTestId('thread-header')).toBeVisible();
        await expect(page.getByTestId('transcript-overlay')).toHaveCount(0);
    });
});

test('a thread that Yak started from an alert and that stopped after CI failed shows it', async ({ yak, page }) => {
    await yak.open('thread/conversation/alert-ci-failed');

    await expect(page.getByTestId('thread-message-via')).toContainText('from');
    await expect(page.getByTestId('thread-composer-hint')).toContainText('Your first message makes you the owner.');
    await expect(page.getByTestId('thread-status-pill')).toContainText('Failed');
    await expect(page.getByTestId('request-status')).toHaveCount(0);
    await expect(page.getByTestId('request-responsible')).toHaveCount(0);
    await expect(page.getByTestId('environment-ci')).toContainText('Failed, attempt 2 of');
});

test.describe('a person a private thread is shared with', () => {
    test('sees no run footer while a run is active', async ({ yak, page }) => {
        await yak.open('thread/conversation/channel-shared', (props) => {
            props.runs[0].isActive = true;
        });

        await expect(page.getByTestId('thread-header')).toBeVisible();
        await expect(page.getByTestId('run-footer')).toHaveCount(0);
        await expect(page.getByTestId('run-log-button')).toHaveCount(0);
    });

    test('sees the run footer once the run completed', async ({ yak, page }) => {
        await yak.open('thread/conversation/channel-shared', (props) => {
            props.lastReadSequence = 4;
        });

        await page.getByTestId('thread-steps-toggle').click();

        await expect(page.getByTestId('run-footer')).toBeVisible();
    });
});
