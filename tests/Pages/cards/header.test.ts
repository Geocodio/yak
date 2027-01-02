import { openFromMenu, openPalette } from '../shell/helpers.ts';
import { expect, test } from '../support/yak.ts';

const openPullRequest = (page: import('playwright/test').Page) => page.getByTestId('thread-header-open-pr').getByTestId('open-pull-request');

test.describe('the Open PR button', () => {
    test('a private thread opens the pull request with one click, which is the agreement to publish', async ({ yak, page }) => {
        await yak.open('thread/cards/private-owner');

        await openPullRequest(page).click();

        expect((await yak.waitForSent('POST', '/threads/thread01/pull-request')).body).toMatchObject({ acknowledged_private_publish: true });
    });

    test('a private thread records a walkthrough and opens the pull request with one click', async ({ yak, page }) => {
        await yak.open('thread/cards/private-owner');

        await page.getByTestId('thread-header-open-pr').getByTestId('open-pull-request-menu').click();
        await page.getByTestId('record-walkthrough-and-open-pull-request').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/messages')).body).toMatchObject({ intent: 'record_walkthrough_and_open_pr', acknowledged_private_publish: true });
    });

    test('a private thread opens the pull request from the command palette without a question', async ({ yak, page }) => {
        await yak.open('thread/cards/private-owner');

        await openPalette(page);
        await page.getByTestId('app-palette').fill('pull request');
        await page.getByTestId('palette-action-thread-create-pull-request').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/pull-request')).body).toMatchObject({ acknowledged_private_publish: true });
    });

    test('a team thread opens the pull request with no dialog and says so at once', async ({ yak, page }) => {
        await yak.open('thread/cards/ready-for-pull-request');
        yak.answer('POST', '/threads/thread01/pull-request', () => {
            yak.props.thread.pullRequestOpening = { state: 'opening', error: null, at: '2026-03-02T09:30:01+00:00' };
        });

        await openPullRequest(page).click();

        await expect(page.getByText('Opening the pull request')).toBeVisible();
        await expect(openPullRequest(page)).toContainText('Opening PR…');
        await expect(openPullRequest(page)).toBeDisabled();
        expect((await yak.waitForSent('POST', '/threads/thread01/pull-request')).body).not.toHaveProperty('acknowledged_private_publish');
    });

    test('a failed opening frees the button and says why', async ({ yak, page }) => {
        await yak.open('thread/cards/ready-for-pull-request');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);
        yak.answer('POST', '/threads/thread01/pull-request', () => {
            yak.props.thread.pullRequestOpening = { state: 'opening', error: null, at: '2026-03-02T09:30:01+00:00' };
        });
        await openPullRequest(page).click();
        await expect(openPullRequest(page)).toContainText('Opening PR…');

        yak.props.thread.pullRequestOpening = { state: 'failed', error: 'GitHub said: Validation Failed', at: '2026-03-02T09:30:05+00:00' };
        yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, pullRequestOpening: 'failed', showKey: 'second' });

        await expect(page.getByText('GitHub said: Validation Failed').first()).toBeVisible();
        await expect(openPullRequest(page)).toHaveText('Open PR');
        await expect(openPullRequest(page)).toBeEnabled();
    });

    test('the arrow offers to record a walkthrough, with or without opening the PR', async ({ yak, page }) => {
        await yak.open('thread/cards/ready-for-pull-request');

        await page.getByTestId('open-pull-request-menu').click();

        await expect(page.getByTestId('open-pull-request-menu-open')).toBeVisible();
        await expect(page.getByTestId('record-walkthrough')).toBeVisible();
        await expect(page.getByTestId('record-walkthrough-and-open-pull-request')).toBeVisible();
    });

    test('a thread without changes cannot open a pull request and says why, but still records a walkthrough', async ({ yak, page }) => {
        await yak.open('thread/cards/ready-for-pull-request', (props) => {
            props.diffTotals = { additions: 0, deletions: 0, filesCount: 0 };
            props.thread.hasNothingToPublish = true;
        });

        await expect(openPullRequest(page)).toBeDisabled();
        await page.getByTestId('open-pull-request-reason').focus();
        await expect(page.getByRole('tooltip')).toHaveText('No changes to open a pull request for');

        await page.getByTestId('open-pull-request-menu').click();
        await expect(page.getByTestId('open-pull-request-menu-open')).toHaveAttribute('aria-disabled', 'true');
        await expect(page.getByTestId('record-walkthrough-and-open-pull-request')).toHaveAttribute('aria-disabled', 'true');
        await expect(page.getByTestId('record-walkthrough')).not.toHaveAttribute('aria-disabled', 'true');
    });

    test('a thread with an open pull request keeps Record walkthrough in the arrow menu', async ({ yak, page }) => {
        await yak.open('thread/cards/with-pull-request');
        await expect(page.getByTestId('thread-header-pr')).toContainText('#12');

        await page.getByTestId('view-pull-request-menu').click();

        await expect(page.getByTestId('record-walkthrough')).toBeVisible();
    });

    test('a pull request held for a co-owner shows the wait instead of the button', async ({ yak, page }) => {
        await yak.open('thread/cards/co-owner');

        await expect(page.getByTestId('pull-request-held')).toContainText('Held for a co-owner');
        await expect(page.getByTestId('open-pull-request')).toHaveCount(0);
    });
});

test.describe('the pull request chip in the header', () => {
    test('says Merged for a merged pull request and Closed for one closed without merging', async ({ yak, page }) => {
        await yak.open('thread/cards/pull-request-merged');
        await expect(page.getByTestId('thread-header-pr-state')).toHaveText('Merged');

        await yak.open('thread/cards/pull-request-merged', (props) => {
            props.pullRequest!.state = 'closed';
        });
        await expect(page.getByTestId('thread-header-pr-state')).toHaveText('Closed');
    });
});

test.describe('what the header offers', () => {
    /** The names of its buttons, from left to right. */
    const controls = (page: import('playwright/test').Page) => page.getByTestId('thread-header').getByRole('button').evaluateAll((buttons) => buttons.map((button) => button.getAttribute('aria-label') ?? button.textContent));

    test('a new thread has its project above the title and five controls beside it', async ({ yak, page }) => {
        await yak.open('thread/working', ({ thread }) => Object.assign(thread, { visibility: 'private', isOwner: true, canShare: true }));

        await expect.poll(() => controls(page)).toEqual(['Add to a project', yak.props.thread.title, 'Only you', 'Preview', 'Terminal', 'More actions', 'Overview']);
    });

    test('a turn that changed no file adds nothing to the header', async ({ yak, page }) => {
        await yak.open('thread/working', (props) => {
            props.diffTotals = { additions: 0, deletions: 0, filesCount: 0 };
        });

        await expect(page.getByTestId('thread-dock-toggles').getByRole('button')).toHaveText(['Preview', 'Terminal']);
        await expect(page.getByTestId('thread-header-diff')).toHaveCount(0);
    });

    test('Files comes with the first changed file and Feedback with the first review', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-reviewed', (props) => {
            props.diffTotals = { additions: 12, deletions: 3, filesCount: 22 };
        });

        await expect(page.getByTestId('thread-dock-toggles').getByRole('button')).toHaveText(['Preview', 'Files22', 'Terminal', 'Feedback']);
    });

    test('a view without a tab opens from the menu, and has a tab until it is closed', async ({ yak, page }) => {
        await yak.open('thread/working');
        const tab = page.getByTestId('thread-dock-toggle-agents');
        await expect(page.getByTestId('thread-dock-toggle-preview')).toBeVisible();
        await expect(tab).toHaveCount(0);

        await openFromMenu(page, 'agents');
        await tab.click();

        await expect(tab).toHaveCount(0);
        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-view-agents')).toBeVisible();
    });
});

test.describe('managing a thread from the header', () => {
    test('the star toggles from the menu', async ({ yak, page }) => {
        await yak.open('thread/working');
        yak.answer('POST', '/threads/thread01/star', () => {
            yak.props.thread.isStarred = true;
        });
        const star = page.getByTestId('thread-menu-star');

        await page.getByTestId('thread-menu').click();
        await expect(star).toHaveText('Star thread');
        await star.click();

        await yak.waitForSent('POST', '/threads/thread01/star');
        await page.getByTestId('thread-menu').click();
        await expect(star).toHaveText('Remove star');
    });

    test('closing asks first and sends nothing until it is confirmed', async ({ yak, page }) => {
        await yak.open('thread/working');

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-close').click();

        await expect(page.getByText('Close this thread?')).toBeVisible();
        expect(yak.sentTo('POST', '/threads/thread01/close')).toHaveLength(0);
        await page.getByTestId('thread-close-confirm').click();

        await yak.waitForSent('POST', '/threads/thread01/close');
    });

    test('deleting asks first, then removes the thread', async ({ yak, page }) => {
        await yak.open('thread/working');

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-delete').click();

        await expect(page.getByText('Delete this thread?')).toBeVisible();
        expect(yak.sentTo('DELETE', '/threads/thread01')).toHaveLength(0);
        await page.getByTestId('thread-delete-confirm').click();

        await yak.waitForSent('DELETE', '/threads/thread01');
    });
});

test.describe('renaming the thread', () => {
    test('a click on the title puts the focus in it at once, so it never takes the focus back from another field', async ({ yak, page }) => {
        await yak.open('thread/conversation/long');

        const focused = await page.getByTestId('thread-title-edit').evaluate((button: HTMLElement) => {
            button.click();

            return (document.activeElement as HTMLElement).dataset.testid;
        });

        expect(focused).toBe('thread-title-input');
    });

    test('Rename in the menu puts the focus in the title', async ({ yak, page }) => {
        await yak.open('thread/conversation/long');

        await page.getByTestId('thread-menu').click();
        await page.getByTestId('thread-menu-rename').click();

        await expect(page.getByTestId('thread-menu-rename')).toHaveCount(0);
        await expect(page.getByTestId('thread-title-input')).toBeFocused();
    });
});
