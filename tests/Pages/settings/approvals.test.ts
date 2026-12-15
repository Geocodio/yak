import { expect, test } from '../support/yak.ts';

const updateUrl = '/repos/acme/app/approvals';

test.describe('the approvals of a repository', () => {
    test('counts what each level would approve and says why a pull request waits', async ({ yak, page }) => {
        await yak.open('settings/approvals');

        await expect(page.getByTestId('approvals-level-count-2')).toContainText('Would approve 1 of 5 open PRs');
        await expect(page.getByTestId('approvals-level-count-3')).toContainText('Would approve 2 of 5 open PRs');
        await expect(page.getByTestId('approvals-level-count-5')).toContainText('Would approve 3 of 5 open PRs');
        await expect(page.getByTestId('open-pr-reason-3')).toContainText('Needs DEFCON 5 or higher.');

        await page.getByTestId('approvals-level-3').click();
        await expect(page.getByTestId('open-pr-reason-2')).toContainText('Fits DEFCON 3');
        await expect(page.getByTestId('approvals-order-delta')).toContainText('Would approve 1 more');
    });

    test('offers a review for a pull request that Yak has not reviewed, and none while it is reviewing', async ({ yak, page }) => {
        await yak.open('settings/approvals');

        await expect(page.getByTestId('open-pr-row-4')).toContainText('Waiting');
        await expect(page.getByTestId('open-pr-review-4')).toBeVisible();
        await expect(page.locator('[data-testid="open-pr-row-6"] [aria-live]')).toContainText('Yak is reviewing');
        await expect(page.getByTestId('open-pr-reason-6')).toContainText('Yak is reviewing this commit now.');
        await expect(page.getByTestId('open-pr-review-6')).toHaveCount(0);

        yak.answer('POST', '/repos/acme/app/approvals/review/4', () => {
            yak.props.openPullRequests.rows[3].reviewing = true;
        });
        await page.getByTestId('open-pr-review-4').click();
        await yak.waitForSent('POST', '/repos/acme/app/approvals/review/4');
        await expect(page.locator('[data-testid="open-pr-row-4"] [aria-live]')).toContainText('Yak is reviewing');
    });

    test('polls while a check is pending, goes on while Yak reviews, and stops when nothing is left to wait for', async ({ yak, page }) => {
        await yak.open('settings/approvals', (props) => {
            Object.assign(props.openPullRequests.rows[0], { status: 'pending', changeKind: null, holds: [] });
            props.openPullRequests.pending = 1;
        });
        await expect(page.getByTestId('open-pr-row-1')).toContainText('Checking');

        yak.props.openPullRequests.rows[0].status = 'done';
        yak.props.openPullRequests.rows[0].changeKind = 'no_runtime_change';
        yak.props.openPullRequests.pending = 0;
        await page.clock.fastForward(3500);
        await expect(page.getByTestId('open-pr-row-1')).toContainText('Would approve');

        // Yak still reviews pull request 6, so the page keeps asking until that review has ended.
        yak.props.openPullRequests.rows[4].reviewing = false;
        await expect(async () => {
            await page.clock.fastForward(10_000);
            await expect(page.getByTestId('open-pr-review-6')).toBeVisible({ timeout: 500 });
        }).toPass();

        // One more poll may be on its way while the page takes in the last answer. After it, a minute brings none.
        const pollsInAMinute = async () => {
            const before = yak.sentTo('GET', '/repos/acme/app/approvals').length;
            await page.clock.fastForward(60_000);
            await page.evaluate(() => fetch('/up'));

            return yak.sentTo('GET', '/repos/acme/app/approvals').length - before;
        };
        await expect.poll(pollsInAMinute).toBe(0);
    });

    test('shows the concerns', async ({ yak, page }) => {
        await yak.open('settings/approvals');

        await expect(page.getByTestId('approvals-concerns')).toContainText('Customer charges and invoice writes');
    });

    test('tightens without a confirmation', async ({ yak, page }) => {
        await yak.open('settings/approvals');
        yak.answer('PUT', updateUrl, () => {
            yak.props.approval.level = 1;
            yak.props.approval.mode = 'shadow';
        });

        await page.getByTestId('approvals-level-1').click();
        await page.getByTestId('approvals-transmit').click();

        expect((await yak.waitForSent('PUT', updateUrl)).body).toMatchObject({ level: 1, mode: 'shadow' });
        await expect(page.getByTestId('approvals-confirm')).toHaveCount(0);
        await expect(page.getByTestId('approvals-order')).toHaveCount(0);
    });

    test('asks to confirm before it loosens the level', async ({ yak, page }) => {
        await yak.open('settings/approvals');
        await page.getByTestId('approvals-level-3').click();
        await page.getByTestId('approvals-transmit').click();

        await expect(page.getByTestId('approvals-confirm')).toBeVisible();
        expect(yak.sentTo('PUT', updateUrl)).toHaveLength(0);
    });

    test('stands down in one click, without a confirmation', async ({ yak, page }) => {
        await yak.open('settings/approvals', (props) => {
            props.approval = { ...props.approval, level: 5, mode: 'enforce' };
        });
        await page.getByTestId('approvals-stand-down').click();

        expect((await yak.waitForSent('PUT', updateUrl)).body).toMatchObject({ level: 1, mode: 'shadow' });
    });

    test.describe('without concerns or required checks', () => {
        test('locks arming, blocks every pull request and shows why the last check failed', async ({ yak, page }) => {
            await yak.open('settings/approvals-bare');

            await expect(page.getByTestId('approvals-arm-locked')).toBeVisible();
            await expect(page.getByTestId('approvals-arm-toggle')).toHaveAttribute('data-disabled', '');
            await expect(page.getByTestId('approvals-repository-holds')).toContainText('Blocks every PR');
            await expect(page.getByTestId('approvals-repository-holds')).toContainText('No concerns file');
            await expect(page.getByTestId('open-prs-error')).toContainText('Could not list open pull requests on GitHub.');
            await expect(page.getByTestId('open-prs-error')).toContainText('Check again');
        });
    });

    test.describe('arming runs in the background', () => {
        const withRun = (status: 'pending' | 'failed', message: string | null) => (props: Record<string, any>) => {
            props.actionRuns = { 'arm-approvals': { id: 1, kind: 'arm-approvals', status, message, result: null, startedAt: new Date().toISOString(), finishedAt: status === 'pending' ? null : new Date().toISOString() } };
        };

        test('shows the check of branch protection while it is pending', async ({ yak, page }) => {
            await yak.open('settings/approvals', withRun('pending', null));

            await expect(page.getByTestId('pending-action')).toContainText('Checking required status checks on GitHub before arming');
        });

        test('says why arming failed', async ({ yak, page }) => {
            await yak.open('settings/approvals', withRun('failed', 'Arming is locked: main has no required status checks.'));

            await expect(page.getByTestId('job-failure')).toContainText('Arming is locked: main has no required status checks.');
        });
    });

    test('says that GitHub could not be reached for the repository-wide rules, and retries', async ({ yak, page }) => {
        await yak.open('settings/approvals', (props) => {
            props.repositoryHolds = { state: 'unreachable', data: null, updatedAt: null, error: 'GitHub is down' };
        });

        await expect(page.getByTestId('open-prs-unreachable')).toContainText('Could not reach GitHub');
        await page.getByTestId('open-prs-unreachable').getByRole('button', { name: 'Retry' }).click();
        await yak.waitForSent('POST', '/repos/acme/app/config/refresh');
    });
});
