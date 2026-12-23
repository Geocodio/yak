import { expect, test } from '../support/yak.ts';

const run = (status: 'pending' | 'done') => ({
    id: 41,
    kind: 'github.connect',
    status,
    message: null,
    result: status === 'done' ? { login: 'jane-cooper' } : null,
    startedAt: '2026-03-02T09:29:58Z',
    finishedAt: status === 'done' ? '2026-03-02T09:30:01Z' : null,
});

test('a reconnect that finishes before the page listens still shows, clears the setup bar, and says connected only once', async ({ yak, page }) => {
    let visits = 0;
    // The job finishes between the redirect back and the page joining its channel, so no live event ever reaches it.
    yak.answer('GET', '/settings/devices', () => {
        visits += 1;

        if (visits > 1) {
            yak.props.userActionRuns = { 'github.connect': run('done') };
            yak.props.setup.opensPullRequestsAsYou = true;
        }
    });

    await yak.open('shell/devices', (props) => {
        props.userActionRuns = { 'github.connect': run('pending') };
        props.setup.opensPullRequestsAsYou = false;
    });

    await expect(page.getByTestId('setup-bar')).toHaveAttribute('data-state', 'github-reconnect');

    await expect(page.getByTestId('connect-github.connect')).toContainText('GitHub connected');
    await expect(page.getByTestId('connect-github.connect')).toContainText('You are jane-cooper there.');
    await expect(page.getByTestId('setup-bar')).not.toHaveAttribute('data-state', 'github-reconnect');

    await page.reload();
    await expect(page.getByTestId('rail-settings')).toBeVisible();
    await expect(page.getByTestId('connect-github.connect')).toHaveCount(0);
});
