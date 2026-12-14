import { expect, test } from '../support/yak.ts';

const repositories = 'thread/families/repositories';

test('switches between repository tabs, shows an avatar and a count on each, and promotes a context repository', async ({ yak, page }) => {
    await yak.open(repositories);
    await page.getByTestId('thread-dock-toggle-files').click();

    await expect(page.getByTestId('changes-summary')).toContainText('2 files in 2 repos');
    await expect(page.getByTestId('changes-scratch-note')).toContainText('plus 1 scratch file in acme/docs');
    await expect(page.getByTestId('changes-pull-request-sentence')).toContainText('2 pull requests will open, one per repo with changes.');
    await expect(page.getByTestId('changes-tab-all')).toContainText('All repos');
    await expect(page.getByTestId('changes-tab-all').getByTestId('changes-tab-count')).toHaveText('2');
    await expect(page.getByTestId('changes-tab-acme/web').getByTestId('repo-avatar')).toBeVisible();
    await expect(page.getByTestId('changes-tab-acme/web').getByTestId('changes-tab-count')).toHaveText('1');

    // Every repository has a card with its role, and a context repository says that it gets no pull request.
    await expect(page.getByTestId('changes-repo-card-acme/app')).toContainText('Primary');
    await expect(page.getByTestId('changes-repo-card-acme/web')).toContainText('Changes');
    await expect(page.getByTestId('changes-repo-card-acme/web').getByTestId('changes-file-web.php')).toBeVisible();
    await expect(page.getByTestId('changes-repo-card-acme/docs')).toContainText('Context');
    await expect(page.getByTestId('changes-repo-card-acme/docs')).toContainText('No pull request');

    await page.getByTestId('changes-tab-acme/web').click();
    await expect(page.getByTestId('changes-file-web.php')).toBeVisible();
    await expect(page.getByTestId('changes-file-app.php')).toHaveCount(0);
    await page.getByTestId('changes-tab-acme/docs').click();
    await expect(page.getByTestId('changes-context-callout')).toContainText('acme/docs is context. No pull request is opened');
    await page.getByTestId('changes-promote').click();
    await yak.waitForSent('PATCH', /\/threads\/thread01\/repositories\/.+/);
});

test('shows the Environment rows, with the role of each repository', async ({ yak, page }) => {
    await yak.open(repositories);

    await expect(page.getByTestId('environment-repository-acme/app')).toBeVisible();
    await expect(page.getByTestId('environment-repository-acme/web')).toBeVisible();
    await expect(page.getByTestId('environment-repository-acme/docs')).toContainText('dataset not attached');
});

test('a thread with one repository has no repository tabs', async ({ yak, page }) => {
    await yak.open('thread/families/single-repository');
    await page.getByTestId('thread-dock-toggle-files').click();

    await expect(page.getByTestId('changes-summary')).toContainText('2 files changed');
    await expect(page.getByTestId('changes-repository-tabs')).toHaveCount(0);
});

test('shows the pull requests of a multi-repository thread in merge order, a failing check with its excerpt, and a reorder', async ({ yak, page }) => {
    await yak.open('thread/families/pull-requests-of-repositories');

    await expect(page.getByTestId('conversation-pr-chip-acme/api')).toBeVisible();
    await expect(page.getByTestId('pull-requests-panel')).toBeVisible();
    await expect(page.getByTestId('pull-request-card-acme/api')).toBeVisible();
    await expect(page.getByTestId('pull-request-card-acme/web')).toBeVisible();
    await expect(page.getByTestId('pull-requests-banner')).toContainText('Blocked: CI is failing in acme/web');
    await expect(page.getByTestId('ci-excerpt-acme/web')).toContainText('Expected a Load more button');
    await expect(page.getByTestId('merge-after-acme/web')).toContainText('Merge after acme/api#412');
    await expect(page.getByTestId('merge-connector')).toHaveCount(1);
    await expect(page.getByTestId('pull-requests-panel')).toContainText('How this works');

    await page.getByTestId('merge-order-up-acme/web').click();
    const sent = await yak.waitForSent('PUT', '/threads/thread01/pull-requests/order');
    // The second repository moves in front of the first one.
    expect(sent.body).toMatchObject({ order: [2, 1] });
});

test('says that there are no pull requests yet, and what to expect', async ({ yak, page }) => {
    await yak.open(repositories);

    await expect(page.getByTestId('pull-requests-none')).toBeVisible();
    await expect(page.getByText('No pull requests yet')).toBeVisible();
    await expect(page.getByTestId('pull-requests-expectations')).toContainText('What to expect here');
    await expect(page.getByTestId('pull-requests-expectations')).toContainText('acme/docs gets none, it is context');
    await expect(page.getByText('How pull requests work with several repos')).toBeVisible();
});

test('shows a card for a repository that was added, one whose setup failed and one that was denied, each with its way out', async ({ yak, page }) => {
    await yak.open('thread/families/added-repositories');
    const failed = page.getByTestId('repository-card-acme/web');

    await expect(failed).toContainText('Added a repository');
    await expect(failed.getByTestId('repository-card-status')).toContainText('Added, setup failed');
    await expect(failed).toContainText('Clone acme/web');
    await expect(failed).toContainText('Exit code 1');
    await expect(failed.getByTestId('repository-card-error')).toContainText('Setup did not finish.');
    await expect(failed.getByTestId('repository-retry-setup')).toBeVisible();
    await expect(failed.getByTestId('repository-make-context')).toBeVisible();
    await expect(page.getByTestId('repository-card-acme/secret').getByTestId('repository-card-status')).toContainText('Not added');
    await expect(page.getByTestId('repository-card-acme/secret').getByTestId('repository-card-error')).toContainText('Yak cannot clone acme/secret.');
    await expect(page.getByTestId('repository-open-settings')).toBeVisible();
    await expect(page.getByTestId('repository-remove')).toHaveCount(0);

    const row = page.getByTestId('environment-repository-acme/web');
    await expect(row).toContainText('Setup failed');
    await expect(row).toContainText('Gets a pull request if it changes.');
    await expect(row).toContainText('Retry setup');
    await expect(row).toContainText('Make it context only');
    await expect(row).toContainText('Added by Yak at');
    await expect(page.getByTestId('environment-repository-remove')).toHaveCount(0);
    await expect(row.getByTestId('repo-avatar')).toBeVisible();

    const done = page.getByTestId('repository-card-acme/api');
    await expect(done.getByTestId('repository-card-status')).toHaveText('Added');
    await expect(done).toContainText('Make it context only');
    await expect(done).toContainText('Also listed under Environment');
    await expect(done.getByTestId('repository-card-error')).toHaveCount(0);
});
