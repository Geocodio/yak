import { expect, test } from '../support/yak.ts';

test('the repository list marks only the public repo', async ({ yak, page }) => {
    await yak.open('repositories/index-public');

    await expect(page.getByTestId('repo-row-acme/cli').getByTestId('public-repo-badge')).toHaveText('Public repo');
    await expect(page.getByTestId('repo-row-acme/site').getByTestId('public-repo-badge')).toHaveCount(0);
});

test('the settings of a public repo show the badge in the title and the limits with the active connections', async ({ yak, page }) => {
    await yak.open('repositories/settings/general-public');

    await expect(page.getByTestId('settings-header').getByTestId('public-repo-badge')).toBeVisible();
    const limits = page.getByTestId('public-repo-limits');
    await expect(limits).toContainText('This repo is public on GitHub, so Yak works with less access here.');
    await expect(limits).toContainText('Read code, push branches, open pull requests');
    await expect(page.getByTestId('public-limits-connections')).toHaveText('Active now: Acme Errors, Acme Tracker');
});

test('the limits say that no connection is active when none is', async ({ yak, page }) => {
    await yak.open('repositories/settings/general-public', (props) => {
        props.publicLimits.activeConnections = [];
    });

    await expect(page.getByTestId('public-limits-connections')).toHaveText('None are active');
});

test('a repo whose visibility is not known yet says so and has no badge', async ({ yak, page }) => {
    await yak.open('repositories/settings/general-public', (props) => {
        props.header.isVisibilityUnknown = true;
    });

    await expect(page.getByTestId('settings-header').getByTestId('public-repo-badge')).toHaveCount(0);
    await expect(page.getByTestId('public-repo-limits')).toContainText('Yak does not know yet whether this repo is public. Until it does, the limits for public repos apply.');
});

test('a private repo shows no limits and no badge', async ({ yak, page }) => {
    await yak.open('repositories/settings/general');

    await expect(page.getByTestId('public-repo-limits')).toHaveCount(0);
    await expect(page.getByTestId('settings-header').getByTestId('public-repo-badge')).toHaveCount(0);
});

test('a sidebar row that names its repository shows the globe only for a public one, with its name for a screen reader', async ({ yak, page }) => {
    await yak.open('threads/new', (props) => {
        props.threadList.arrangement = { details: ['status', 'repo'] };
        props.threadList.threads.find((row: { id: string }) => row.id === 'unread01').isPublic = true;
    });

    const row = page.getByTestId('thread-row-unread01');
    await expect(row.getByRole('img', { name: 'Public repo' })).toBeVisible();
    await expect(row.getByTestId('public-repo-badge')).not.toContainText('Public repo');
    await expect(page.getByTestId('thread-row-alone01').getByTestId('public-repo-badge')).toHaveCount(0);
});

test('the thread log marks a row of a public thread', async ({ yak, page }) => {
    await yak.open('threads/log', (props) => {
        props.rows.data.find((row: { id: string }) => row.id === 'linear01').isPublic = true;
    });

    await expect(page.getByTestId('thread-log-row-linear01').getByRole('img', { name: 'Public repo' })).toBeVisible();
});
