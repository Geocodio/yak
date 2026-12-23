import { expect, test } from '../support/yak.ts';

const run = (kind: string, status: 'pending' | 'done' | 'failed', extra: Record<string, unknown> = {}) => ({
    id: 11,
    kind,
    status,
    message: null,
    result: null,
    startedAt: '2026-03-02T09:30:01+00:00',
    finishedAt: status === 'pending' ? null : '2026-03-02T09:30:04+00:00',
    ...extra,
});

const threadChanged = (showKey: string) => ({ status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey });

test.describe('the co-owner card', () => {
    test('links to the changed files when the repository has no list of risky areas', async ({ yak, page }) => {
        await yak.open('thread/cards/co-owner', (props) => {
            Object.assign(props.coOwner!, { areas: [], holdReasons: ['no_profile'], stat: { additions: 6, deletions: 2, files: 1 } });
        });

        await expect(page.getByTestId('co-owner-explanation')).toContainText('The repository has no list of risky areas');
        await expect(page.getByTestId('co-owner-files')).toHaveText('See 1 changed file');
    });

    test('explains the hold, and an approval opens the pull request', async ({ yak, page }) => {
        await yak.open('thread/cards/co-owner');
        const card = page.getByTestId('card-co-owner');

        await expect(card).toContainText('Yak is waiting for a co-owner before it opens the pull request');
        await expect(page.getByTestId('co-owner-explanation')).toContainText('code that you own. Priya asked you just now. If nobody answers by Mar 9 at 9:30 AM, the request ends and the branch stays.');
        await expect(page.getByTestId('co-owner-explanation')).not.toContainText('Held since');
        await expect(page.getByTestId('pull-request-held')).toContainText('Held for a co-owner');
        await expect(page.getByTestId('overview-co-owner')).toContainText('Jane Cooper');
        await expect(card.getByRole('button', { name: 'Approve and open the PR' })).toBeVisible();
        await expect(page.getByTestId('co-owner-request-changes')).toBeVisible();
        await expect(page.getByTestId('co-owner-reject')).toBeVisible();

        yak.answer('POST', '/threads/thread01/co-owner/approve', () => {
            yak.props.actionRuns = { 'co-owner.approve': run('co-owner.approve', 'pending') };
        });
        await page.getByTestId('co-owner-approve').click();

        await expect(page.getByTestId('co-owner-pending')).toBeVisible();
        await expect(page.getByTestId('co-owner-approve')).toBeDisabled();

        yak.props.actionRuns = { 'co-owner.approve': run('co-owner.approve', 'done', { result: { sentence: 'Approved. Yak is opening the pull request.' } }) };
        yak.props.card = null;
        yak.props.coOwner = null;
        yak.props.thread.pullRequestOpening = null;
        yak.props.pullRequest = { number: 7, url: 'https://github.com/acme/app/pull/7', state: 'open', ciStatus: 'none', repo: 'acme/app', additions: 84, deletions: 2, changedFiles: 3 };
        yak.append('thread', threadChanged('approved'));

        await expect(page.getByTestId('thread-header-pr')).toContainText('#7');
        await expect(card).toBeHidden();
        await expect(page.getByTestId('pull-request-held')).toBeHidden();
    });

    test('sends the feedback of request changes, and rejects only after the confirm', async ({ yak, page }) => {
        await yak.open('thread/cards/co-owner');
        const leave = () => {
            yak.props.card = null;
            yak.props.coOwner = null;
        };
        yak.answer('POST', '/threads/thread01/co-owner/request-changes', leave);
        yak.answer('POST', '/threads/thread01/co-owner/reject', leave);

        await page.getByTestId('co-owner-request-changes').click();
        await page.getByTestId('co-owner-feedback-text').fill('Split the headers into separate tasks');
        await page.getByTestId('co-owner-send-feedback').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/co-owner/request-changes')).body).toMatchObject({ feedback: 'Split the headers into separate tasks' });
        await expect(page.getByTestId('card-co-owner')).toBeHidden();

        await yak.open('thread/cards/co-owner');
        await page.getByTestId('co-owner-reject').click();
        await expect(page.getByText('Reject this change?')).toBeVisible();
        expect(yak.sentTo('POST', '/threads/thread01/co-owner/reject')).toHaveLength(0);
        await page.getByTestId('co-owner-reject-confirm').click();

        await yak.waitForSent('POST', '/threads/thread01/co-owner/reject');
        await expect(page.getByTestId('card-co-owner')).toBeHidden();
    });

    test('shows a refused decision in the card and keeps the request', async ({ yak, page }) => {
        await yak.open('thread/cards/co-owner');
        yak.answer('POST', '/threads/thread01/co-owner/approve', () => {
            yak.props.actionRuns = { 'co-owner.approve': run('co-owner.approve', 'pending') };
        });

        await page.getByTestId('co-owner-approve').click();
        await expect(page.getByTestId('co-owner-pending')).toBeVisible();

        yak.props.actionRuns = { 'co-owner.approve': run('co-owner.approve', 'failed', { message: 'Someone already decided this request.', result: { reason: 'already_resolved' } }) };
        yak.append('thread', threadChanged('refused'));

        await expect(page.getByTestId('co-owner-run-failure')).toContainText('Someone already decided this request.');
        await expect(page.getByTestId('card-co-owner')).toBeVisible();
    });

    test('shows the requester who was asked, with withdraw in place of the decision buttons', async ({ yak, page }) => {
        await yak.open('thread/cards/co-owner-requester');
        const card = page.getByTestId('card-co-owner');

        await expect(card).toContainText('Jane Cooper was asked.');
        await expect(card.getByRole('button', { name: 'Withdraw' })).toBeVisible();
        await expect(page.getByTestId('co-owner-approve')).toHaveCount(0);

        yak.answer('POST', '/threads/thread01/co-owner/withdraw', () => {
            yak.props.card = null;
            yak.props.coOwner = null;
        });
        await card.getByRole('button', { name: 'Withdraw' }).click();

        await yak.waitForSent('POST', '/threads/thread01/co-owner/withdraw');
        await expect(card).toBeHidden();
    });

    test('asks a person without a linked GitHub account to connect it, and a read-only one to check access', async ({ yak, page }) => {
        await yak.open('thread/cards/co-owner', ({ coOwner }) => {
            coOwner!.viewer = { isRequester: false, isLinked: false, login: null, access: 'unlinked' };
        });
        await expect(page.getByTestId('co-owner-connect')).toContainText('Connect GitHub to approve.');
        await expect(page.getByTestId('co-owner-approve')).toHaveCount(0);

        await yak.open('thread/cards/co-owner', ({ coOwner }) => {
            coOwner!.viewer = { isRequester: false, isLinked: true, login: 'reader', access: 'read' };
        });
        await expect(page.getByTestId('co-owner-no-access')).toContainText('no write access');
        await expect(page.getByTestId('co-owner-approve')).toHaveCount(0);
    });

    test('shows the notice instead of the connect button in a session from the Mac app', async ({ yak, page }) => {
        await yak.open('thread/cards/co-owner', (props) => {
            props.coOwner!.viewer = { isRequester: false, isLinked: false, login: null, access: 'unlinked' };
            props.isDesktopSession = true;
        });

        await expect(page.getByTestId('co-owner-connect').getByTestId('desktop-notice')).toHaveText('Use your browser for this. The Yak app cannot add devices, keys or accounts.');
        await expect(page.getByRole('button', { name: 'Connect GitHub' })).toHaveCount(0);
    });

    test('keeps a typed request-changes reason when the phone gets taller', async ({ yak, page }) => {
        await page.setViewportSize({ width: 375, height: 667 });
        await yak.open('thread/cards/co-owner');
        await page.getByTestId('co-owner-request-changes').click();
        await page.getByTestId('co-owner-feedback-text').fill('Split the headers into separate tasks');

        await page.setViewportSize({ width: 375, height: 812 });

        await expect(page.getByTestId('co-owner-feedback-text')).toHaveValue('Split the headers into separate tasks');
    });

    test.describe('on a phone', () => {
        test.use({ viewport: { width: 375, height: 667 }, isMobile: true, hasTouch: true });

        test('keeps the composer, and its Send button once the field is tapped, on screen with the card above it', async ({ yak, page }) => {
            await yak.open('thread/cards/co-owner');
            await expect(page.getByTestId('thread-cards')).toBeVisible();
            await page.getByTestId('thread-composer-input').tap();

            for (const testId of ['thread-composer', 'thread-composer-input', 'thread-send']) {
                await expect(page.getByTestId(testId)).toBeInViewport({ ratio: 1 });
            }
            await expect.poll(() => page.evaluate(() => document.documentElement.scrollHeight <= window.innerHeight + 1)).toBe(true);
            await expect(page.getByTestId('co-owner-approve')).toBeVisible();
        });
    });
});

test.describe('the early warning card', () => {
    test('lets the requester pick a co-owner, and the card goes away', async ({ yak, page }) => {
        await yak.open('thread/cards/early-warning');
        await expect(page.getByTestId('card-early-warning')).toContainText('API response pipeline (high risk)');
        yak.answer('POST', '/threads/thread01/co-owner/tag', () => {
            yak.props.card = null;
            yak.props.earlyWarning = null;
        });

        const picker = page.getByTestId('early-warning-picker').getByRole('combobox');
        await expect(picker).toBeEnabled();
        await picker.click();
        await page.getByText('Sam Lee, write access').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/co-owner/tag')).body).toMatchObject({ user_id: expect.any(Number) });
        await expect(page.getByTestId('card-early-warning')).toBeHidden();
    });
});
