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
    await expect(page.getByTestId('environment-repository-acme/web')).toContainText('dataset not attached');
    await expect(page.getByTestId('environment-repository-acme/docs')).toContainText('Read only');
});

test('fetches the environment again when the thread changes, and not on a timer', async ({ yak, page }) => {
    await yak.open(repositories);
    await expect(page.getByTestId('environment-repository-acme/web')).toBeVisible();
    const fetches = () => yak.sentTo('GET', '/threads/thread01/environment').length;
    const before = fetches();

    await page.clock.runFor(10_000);
    expect(fetches()).toBe(before);

    yak.answers['/threads/thread01/environment'].repositories[1].setupStatus = 'cloning';
    yak.props.thread.repositories[1].setupStatus = 'cloning';
    yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'repository-cloning' });

    await expect(page.getByTestId('environment-repository-acme/web')).toContainText('Cloning');
});

test('shows that the pull request was merged while the panel stays open', async ({ yak, page }) => {
    await yak.open(repositories, (props) => {
        props.pullRequest = { number: 42, url: 'https://github.com/acme/app/pull/42', state: 'open' };
    }, undefined, (saved) => {
        saved.answers!['/threads/thread01/environment'].pullRequest = { number: 42, url: 'https://github.com/acme/app/pull/42', state: 'open' };
    });
    await expect(page.getByTestId('environment-pull-request')).toContainText(/open/i);

    yak.answers['/threads/thread01/environment'].pullRequest.state = 'merged';
    yak.props.pullRequest.state = 'merged';
    yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'pull-request-merged' });

    await expect(page.getByTestId('environment-pull-request')).toContainText(/merged/i);
});

test('shows that the deployment came up while the panel stays open', async ({ yak, page }) => {
    await yak.open(repositories, undefined, undefined, (saved) => {
        saved.answers!['/threads/thread01/environment'].deployment = { url: 'https://x.preview.example.com', status: 'starting' };
    });
    await expect(page.getByTestId('environment-deployment')).toContainText('starting');

    yak.answers['/threads/thread01/environment'].deployment.status = 'running';
    await page.clock.runFor(3000);

    await expect(page.getByTestId('environment-deployment')).toContainText('running');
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

test('keeps each pull request chip on one line: a long title or repository name truncates and the CI badge never wraps', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await yak.open('thread/families/pull-requests-of-repositories', undefined, undefined, (saved) => {
        const rows = (saved.answers!['/threads/thread01/pull-requests'] as { pullRequests: Array<Record<string, unknown>> }).pullRequests;
        const passing = { status: 'passing', passedChecks: 3, totalChecks: 3, checks: [] };
        const title = 'Typing a team or user ID (digits only, for example 353564) into the command palette or the search box now finds it';
        Object.assign(rows[0], { title, titleHtml: title, ci: passing });
        Object.assign(rows[1], { repo: 'acme/customer-notifications-service', number: 12345, ci: passing });
    });

    for (const repo of ['acme/api', 'acme/customer-notifications-service']) {
        const chip = page.getByTestId(`conversation-pr-chip-${repo}`);
        const badge = chip.getByText('CI passing', { exact: true });
        await expect(badge).toBeVisible();

        // One rectangle per rendered line of the badge text.
        const badgeLines = await badge.evaluate((element) => {
            const range = document.createRange();
            range.selectNodeContents(element);

            return new Set(Array.from(range.getClientRects(), (rect) => Math.round(rect.top))).size;
        });
        expect(badgeLines).toBe(1);

        const badgeBox = await badge.boundingBox();
        const chipBox = await chip.boundingBox();
        expect(chipBox!.x + chipBox!.width).toBeLessThanOrEqual(390);
        expect(badgeBox!.x + badgeBox!.width).toBeLessThanOrEqual(chipBox!.x + chipBox!.width);
    }
});

test('shows the full reference and title of a cut-off pull request chip on hover, and no tooltip when nothing is cut off', async ({ yak, page }) => {
    const longTitle = 'Typing a team or user ID (digits only, for example 353564) into the command palette or the search box now finds it';
    await page.setViewportSize({ width: 390, height: 844 });
    await yak.open('thread/families/pull-requests-of-repositories', undefined, undefined, (saved) => {
        const rows = (saved.answers!['/threads/thread01/pull-requests'] as { pullRequests: Array<Record<string, unknown>> }).pullRequests;
        Object.assign(rows[0], { title: longTitle, titleHtml: longTitle });
        Object.assign(rows[1], { title: 'Fix', titleHtml: 'Fix', ci: null });
    });

    await page.getByTestId('conversation-pr-chip-acme/api').hover();
    await expect(page.getByRole('tooltip')).toHaveText(`acme/api#412 ${longTitle}`);

    await page.getByTestId('conversation-pr-chip-acme/web').hover();
    await expect(page.getByRole('tooltip')).toHaveCount(0);
});

test('shows a title and the related pull requests note formatted from their Markdown, without the heading', async ({ yak, page }) => {
    await yak.open('thread/families/pull-requests-of-repositories', undefined, undefined, (saved) => {
        const rows = (saved.answers!['/threads/thread01/pull-requests'] as { pullRequests: Array<Record<string, unknown>> }).pullRequests;
        Object.assign(rows[0], { title: 'Look up `353564` by ID', titleHtml: 'Look up <code>353564</code> by ID' });
    });

    const card = page.getByTestId('pull-request-card-acme/api');
    await expect(card.locator('code', { hasText: '353564' })).toBeVisible();
    await expect(card).not.toContainText('`');
    await expect(page.getByTestId('conversation-pr-chip-acme/api').locator('code', { hasText: '353564' })).toBeVisible();

    await page.getByTestId('sibling-block-acme/api').click();
    await expect(card.locator('ol li')).toHaveCount(2);
    await expect(card).toContainText('Merge order is a suggestion.');
    await expect(card).not.toContainText('Related pull requests');
    await expect(card).not.toContainText('###');
});

test('says who opened each pull request and offers the starter to connect GitHub when Yak opened it', async ({ yak, page }) => {
    await yak.open('thread/families/pull-requests-of-repositories', undefined, undefined, (saved) => {
        const rows = (saved.answers!['/threads/thread01/pull-requests'] as { pullRequests: Array<Record<string, unknown>> }).pullRequests;
        Object.assign(rows[0], { authorLogin: 'yak-app[bot]', authorIsYak: true, canConnectGitHub: true });
        Object.assign(rows[1], { authorLogin: 'jane-cooper', authorIsYak: false, canConnectGitHub: false });
    });

    const yakRow = page.getByTestId('pull-request-author-acme/api');
    await expect(yakRow).toContainText('by Yak · Connect GitHub');
    await expect(yakRow.getByRole('link', { name: 'Connect GitHub' })).toHaveAttribute('href', /\/settings\/github\/connect\?return=/);
    await expect(page.getByTestId('pull-request-author-acme/web')).toHaveText('by jane-cooper');
    await expect(page.getByTestId('pull-request-connect-github-acme/web')).toHaveCount(0);
});

test('says that there are no pull requests yet, and what to expect', async ({ yak, page }) => {
    await yak.open(repositories);

    await expect(page.getByTestId('pull-requests-none')).toBeVisible();
    await expect(page.getByText('No pull requests yet')).toBeVisible();
    await expect(page.getByTestId('pull-requests-expectations')).toContainText('What to expect here');
    await expect(page.getByTestId('pull-requests-expectations')).toContainText('acme/docs is read only');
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

const asAdmin = (props: { auth: { user: { isAdmin: boolean } | null } }) => {
    props.auth.user!.isAdmin = true;
};

test('gives an admin a button to connect a repository the GitHub app can see, and the repository as an object', async ({ yak, page }) => {
    await yak.open('thread/families/added-repositories', asAdmin);
    const card = page.getByTestId('repository-card-acme/secret');

    await expect(card).toHaveAttribute('data-cause', 'not_in_yak');
    await expect(card.getByTestId('repository-visibility')).toHaveText('Private');
    await expect(card.getByTestId('repository-object')).toContainText('Loads vendor CSV exports');
    await expect(card.getByTestId('repository-facts')).toContainText('Python');
    await expect(card.getByTestId('repository-check-app')).toHaveAttribute('data-status', 'done');
    await expect(card.getByTestId('repository-check-yak')).toHaveAttribute('data-status', 'todo');
    await expect(card.getByTestId('repository-connect')).toHaveAttribute('href', /\/repos\/create\?repo=acme%2Fsecret&thread=thread01$/);
    await expect(card).toContainText('Yak continues this request once it');
    await expect(card.getByTestId('repository-ask-admin')).toHaveCount(0);
});

test('lets a member ask the admins, and says who was asked once somebody did', async ({ yak, page }) => {
    await yak.open('thread/families/added-repositories');
    const card = page.getByTestId('repository-card-acme/secret');

    await expect(card.getByTestId('repository-connect')).toHaveCount(0);
    await expect(card.getByTestId('repository-admins')).toContainText('Mia Admin');
    await expect(card).toContainText('A Yak admin or an admin of the repository on GitHub can connect it.');
    await expect(card.getByTestId('repository-connect-as-github-admin')).toHaveAttribute('href', /\/repos\/create\?repo=acme%2Fsecret&thread=thread01$/);
    await expect(page.getByTestId('repository-card-acme/ghost').getByTestId('repository-connect-as-github-admin')).toHaveCount(0);
    await card.getByTestId('repository-ask-admin').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/repository-access/ask');
    expect(sent.body).toMatchObject({ repo: 'acme/secret' });

    const asked = page.getByTestId('repository-card-acme/asked');
    await expect(asked.getByTestId('repository-asked')).toContainText('Asked Mia Admin');
    await expect(asked.getByTestId('repository-ask-admin')).toHaveCount(0);
});

test('offers the GitHub app install and a check again when the app cannot see the repository', async ({ yak, page }) => {
    await yak.open('thread/families/added-repositories');
    const card = page.getByTestId('repository-card-acme/ghost');

    await expect(card).toHaveAttribute('data-cause', 'app_missing');
    await expect(card.getByTestId('repository-check-app')).toHaveAttribute('data-status', 'missing');
    await expect(card.getByTestId('repository-check-yak')).toHaveAttribute('data-status', 'waiting');
    await expect(card.getByTestId('repository-install-note')).toContainText('Only an owner of the acme GitHub organization');
    await expect(card.getByTestId('repository-ask-admin')).toBeVisible();
    await card.getByTestId('repository-check-again').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/repository-access/check');
    expect(sent.body).toMatchObject({ repo: 'acme/ghost' });
});

test('shows a card stored before Yak told the causes apart with what Yak said then, and a check again', async ({ yak, page }) => {
    await yak.open('thread/families/added-repositories');
    yak.append('repository', { id: null, repo: 'acme/old', role: 'changes', state: 'no_access', path: null, reason: null, cloneSeconds: null, setupSeconds: null, output: null, error: 'Install the Yak GitHub app on acme/old, or ask an admin.' });
    const card = page.getByTestId('repository-card-acme/old');

    await expect(card).toHaveAttribute('data-cause', 'unknown');
    await expect(card).toContainText('Install the Yak GitHub app on acme/old, or ask an admin.');
    await expect(card.getByTestId('repository-checklist')).toHaveCount(0);
    await card.getByTestId('repository-check-again').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/repository-access/check');
    expect(sent.body).toMatchObject({ repo: 'acme/old' });
});

test('collapses a connected repository to one row', async ({ yak, page }) => {
    await yak.open('thread/families/added-repositories');
    const card = page.getByTestId('repository-card-acme/docs');

    await expect(card).toHaveAttribute('data-state', 'connected');
    await expect(card).toContainText('Connected acme/docs');
    await expect(card.getByTestId('repository-connect')).toHaveCount(0);
});

const deniedCard = { id: null, role: 'changes', state: 'no_access', path: null, reason: null, cloneSeconds: null, setupSeconds: null, output: null, error: 'x', github: null, admins: [{ id: 1, name: 'Mia Admin' }], askedBy: null, askedAt: null };

test('leads an admin to the settings of a switched-off repository to turn it back on', async ({ yak, page }) => {
    await yak.open('thread/families/added-repositories', asAdmin);
    yak.append('repository', { ...deniedCard, repo: 'acme/off', cause: 'inactive', repositorySlug: 'acme/off' });
    const card = page.getByTestId('repository-card-acme/off');

    await expect(card).toHaveAttribute('data-cause', 'inactive');
    await expect(card.getByTestId('repository-turn-on')).toHaveAttribute('href', /\/repos\/acme\/off\/edit$/);
    await expect(card.getByTestId('repository-connect')).toHaveCount(0);
});

test('leads a GitHub admin of a switched-off repository to its settings', async ({ yak, page }) => {
    await yak.open('thread/families/added-repositories');
    yak.append('repository', { ...deniedCard, repo: 'acme/off', cause: 'inactive', repositorySlug: 'acme/off' });
    const card = page.getByTestId('repository-card-acme/off');

    await expect(card.getByTestId('repository-connect-as-github-admin')).toHaveAttribute('href', /\/repos\/acme\/off\/edit$/);
    await expect(card.getByTestId('repository-turn-on')).toHaveCount(0);
});

test('tells a member plainly when no admin could get the notification', async ({ yak, page }) => {
    await yak.open('thread/families/added-repositories');
    yak.append('repository', { ...deniedCard, repo: 'acme/quiet', cause: 'not_in_yak', noAdminNotified: true });
    const card = page.getByTestId('repository-card-acme/quiet');

    await expect(card.getByTestId('repository-no-admin-notified')).toContainText('No admin can get a notification yet.');
    await expect(card.getByTestId('repository-asked')).toHaveCount(0);
});

test('offers a check again on a card that waits for an admin, for a member and an admin', async ({ yak, page }) => {
    await yak.open('thread/families/added-repositories');
    await page.getByTestId('repository-card-acme/secret').getByTestId('repository-check-again').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/repository-access/check');
    expect(sent.body).toMatchObject({ repo: 'acme/secret' });
});

test('shows a check again to an admin on a card that is waiting to be connected', async ({ yak, page }) => {
    await yak.open('thread/families/added-repositories', asAdmin);

    await expect(page.getByTestId('repository-card-acme/secret').getByTestId('repository-check-again')).toBeVisible();
});

test('brings the ask back an hour after a member asked, and asks again with it', async ({ yak, page }) => {
    await yak.open('thread/families/added-repositories');
    const asked = page.getByTestId('repository-card-acme/asked');

    await expect(asked.getByTestId('repository-asked')).toContainText('Asked Mia Admin');
    await expect(asked.getByTestId('repository-ask-admin')).toHaveCount(0);

    await page.clock.fastForward('02:00:00');

    await expect(asked.getByTestId('repository-ask-admin')).toHaveText('Ask again');
    await expect(asked.getByTestId('repository-asked')).toContainText('Asked Mia Admin');
    await asked.getByTestId('repository-ask-admin').click();

    const sent = await yak.waitForSent('POST', '/threads/thread01/repository-access/ask');
    expect(sent.body).toMatchObject({ repo: 'acme/asked' });
});

test('hides the setup buttons from a member on the runs page', async ({ yak, page }) => {
    await yak.open('repositories/runs/failed', (props) => {
        props.header.canEdit = false;
        props.rerunSetupUrl = null;
        props.researchUrl = null;
        props.canResearch = false;
        props.selected.canRetry = false;
        props.selected.retryUrl = null;
    });

    await expect(page.getByTestId('run-row-fa11ed01')).toBeVisible();
    await expect(page.getByTestId('run-setup-again')).toHaveCount(0);
    await expect(page.getByTestId('research-again')).toHaveCount(0);
    await expect(page.getByTestId('run-retry')).toHaveCount(0);
});

test('hides the .yak strip actions from a member', async ({ yak, page }) => {
    await yak.open('repositories/settings/general', (props) => {
        props.header.canEdit = false;
    });

    await expect(page.getByTestId('yak-config-strip')).toBeVisible();
    await expect(page.getByTestId('yak-config-migrate')).toHaveCount(0);
});

test('keeps the account choice of a member editable while the settings are read-only', async ({ yak, page }) => {
    await yak.open('repositories/settings/accounts', (props) => {
        props.header.canEdit = false;
        props.claudeAccounts.routing.canRouteTeamWork = false;
    });

    await expect(page.getByTestId('settings-read-only')).toHaveCount(0);
    await expect(page.locator('fieldset[disabled]')).toHaveCount(0);
    await expect(page.getByTestId('no-accounts')).toBeVisible();
    await expect(page.getByTestId('route-acme/site-reviews')).toBeDisabled();
});

test('the settings name the shared account that a person put their threads on', async ({ yak, page }) => {
    await yak.open('repositories/settings/accounts', (props) => {
        const shared = props.claudeAccounts.accounts[0];
        props.claudeAccounts.accounts = [{ ...shared, id: 2, name: 'Personal', isSystem: false, isDefault: true }, shared];
        props.claudeAccounts.mySetting.accountId = shared.id;
    });

    await expect(page.getByTestId('resolved')).toContainText('Yak Acme');
});

test('an idea only reads repositories, so it offers no change of one', async ({ yak, page }) => {
    await yak.open(repositories, (props) => {
        props.idea = { rest: null, ticket: 'none', isLimited: false };
    });
    await page.getByTestId('thread-dock-toggle-files').click();
    await page.getByTestId('changes-tab-acme/docs').click();

    await expect(page.getByTestId('changes-context-callout')).toContainText('An idea only reads repos.');
    await expect(page.getByTestId('changes-promote')).toHaveCount(0);
});
