import { expect, test, type Yak } from '../support/yak.ts';

const detect = (yak: Yak) => yak.answer('GET', '/repos/github-detect', { json: { ciSystem: 'github_actions', state: 'ready' } });

test.describe('adding several repositories', () => {
    test('shows skeleton rows while the list loads, then only the active repositories', async ({ yak, page }) => {
        let catalog: unknown;
        await yak.open('repositories/create', (props) => {
            catalog = props.catalog;
            props.catalog = { state: 'loading', repositories: [], error: null, onYakCount: 0, connect: null, accounts: [] };
        });
        // The page asks again while it waits; the second answer carries the list.
        yak.answer('GET', '/repos/create', () => {
            yak.props.catalog = catalog;
        });

        await expect(page.getByTestId('catalog-loading')).toBeVisible();
        await page.clock.fastForward(16_000);
        await expect(page.getByTestId('catalog-rows')).toBeVisible();
        await expect(page.getByTestId('filter-active')).toContainText('3');
        await expect(page.getByTestId('filter-all')).toContainText('5');
        await expect(page.getByTestId('add-row-acme/legacy-tools')).toHaveCount(0);
    });

    test('selects rows, turns review off for one, and adds them in one post', async ({ yak, page }) => {
        await yak.open('repositories/create');
        detect(yak);
        yak.answer('POST', '/repos/bulk', () => {});

        await page.getByRole('checkbox', { name: 'Select acme/widgets' }).click();
        await page.getByRole('checkbox', { name: 'Select acme/gadgets' }).click();
        await expect(page.getByTestId('selection-summary')).toHaveText('2 repositories selected · Yak checks on 2 of 2');

        await page.getByTestId('add-row-acme/gadgets').getByRole('switch').first().click();
        await expect(page.getByTestId('selection-summary')).toHaveText('2 repositories selected · Yak checks on 1 of 2');
        await expect(page.getByTestId('add-row-acme/widgets')).toContainText('GitHub Actions');

        await page.getByTestId('save-repository').click();

        const sent = await yak.waitForSent('POST', '/repos/bulk');
        expect(sent.body.repositories.map((item: { selected_github_repo: string; pr_review_enabled: boolean }) => [item.selected_github_repo, item.pr_review_enabled])).toEqual([['acme/widgets', true], ['acme/gadgets', false]]);
        expect(sent.body.apply_to_open_prs).toBe(true);
    });

    test('shows a server error inside its row and keeps the selection', async ({ yak, page }) => {
        await yak.open('repositories/create');
        detect(yak);
        yak.answer('POST', '/repos/bulk', () => {
            yak.props.errors = { 'repositories.1.sentry_projects.0': '"acme-web" is already linked to widgets.' };
            yak.props.added = ['acme/widgets'];
        });

        await page.getByRole('checkbox', { name: 'Select acme/widgets' }).click();
        await page.getByRole('checkbox', { name: 'Select acme/gadgets' }).click();
        await page.getByTestId('save-repository').click();

        await expect(page.getByTestId('row-errors-acme/gadgets')).toContainText('"acme-web" is already linked to widgets.');
        await expect(page.getByTestId('details-acme/gadgets')).toBeVisible();
        await expect(page.getByTestId('added-banner')).toContainText('1 added');
        await expect(page.getByTestId('selection-summary')).toHaveText('1 repository selected · Yak checks on 1 of 1');
    });

    test('shows the error of a selected repository that the search hides', async ({ yak, page }) => {
        await yak.open('repositories/create');
        detect(yak);
        yak.answer('POST', '/repos/bulk', () => {
            yak.props.errors = { 'repositories.0.selected_github_repo': 'acme/widgets is already on Yak.' };
        });

        await page.getByRole('checkbox', { name: 'Select acme/widgets' }).click();
        await page.getByTestId('repository-search').fill('gadgets');
        await expect(page.getByTestId('add-row-acme/widgets')).toHaveCount(0);
        await page.getByTestId('save-repository').click();

        await expect(page.getByTestId('row-errors-acme/widgets')).toContainText('already on Yak');
    });

    test('shows the error of a repository that the reloaded list no longer offers', async ({ yak, page }) => {
        await yak.open('repositories/create');
        detect(yak);
        yak.answer('POST', '/repos/bulk', () => {
            yak.props.errors = { 'repositories.0.selected_github_repo': 'acme/widgets is already on Yak.' };
            yak.props.catalog.repositories = yak.props.catalog.repositories.filter((repository: { fullName: string }) => repository.fullName !== 'acme/widgets');
        });

        await page.getByRole('checkbox', { name: 'Select acme/widgets' }).click();
        await page.getByTestId('save-repository').click();

        await expect(page.getByTestId('repository-form-errors')).toContainText('acme/widgets: acme/widgets is already on Yak.');
    });

    test('filters by search and by selection, and says when nothing matches', async ({ yak, page }) => {
        await yak.open('repositories/create');
        detect(yak);

        await page.getByTestId('repository-search').fill('zzz');
        await expect(page.getByText('No repositories match “zzz”')).toBeVisible();

        await page.getByTestId('repository-search').fill('');
        await page.getByTestId('filter-all').click();
        await page.getByRole('checkbox', { name: 'Select acme/legacy-tools' }).click();
        await page.getByTestId('filter-selected').click();
        await expect(page.getByTestId('catalog-rows').getByRole('listitem')).toHaveCount(1);
    });

    test('shows the GitHub error in place of the list, with the health page link', async ({ yak, page }) => {
        await yak.open('repositories/create-unreachable');

        await expect(page.getByTestId('catalog-error')).toContainText('The GitHub App is not connected yet.');
        await expect(page.getByTestId('catalog-error').getByRole('link', { name: 'Open the health page' })).toHaveAttribute('href', '/health');
        await expect(page.getByTestId('save-repository')).toBeDisabled();
    });
});

test.describe('the GitHub accounts beside the list', () => {
    test('opens GitHub on the own account, and asks again when the person comes back', async ({ yak, page }) => {
        await yak.open('repositories/create');
        yak.answer('POST', '/repos/github-accounts/check', () => {
            yak.props.catalog.accounts[1] = { login: 'jane-cooper', isPersonal: true, state: 'connected', url: 'https://github.com/settings/installations/7' };
            yak.props.catalog.repositories.push({ ...yak.props.catalog.repositories[0], id: 99, fullName: 'jane-cooper/trail-maps', name: 'trail-maps' });
        });

        await expect(page.getByTestId('github-account-acme')).toContainText('Connected');
        await expect(page.getByTestId('github-account-jane-cooper')).toContainText('No repositories chosen');
        const choose = page.getByTestId('choose-personal-repositories');
        await expect(choose).toHaveAttribute('href', 'https://github.com/apps/yak-acme/installations/new/permissions?suggested_target_id=101');

        await page.evaluate(() => window.dispatchEvent(new Event('focus')));
        expect(yak.sentTo('POST', '/repos/github-accounts/check')).toHaveLength(0);

        await choose.evaluate((link) => link.addEventListener('click', (event) => event.preventDefault()));
        await choose.click();
        await page.evaluate(() => window.dispatchEvent(new Event('focus')));

        await yak.waitForSent('POST', '/repos/github-accounts/check');
        await expect(page.getByTestId('github-account-jane-cooper')).toContainText('Connected');
        await expect(page.getByTestId('add-row-jane-cooper/trail-maps')).toContainText('jane-cooper/trail-maps');
    });

    test('says that the app must be public first, without a button that leads nowhere', async ({ yak, page }) => {
        await yak.open('repositories/create', (props) => {
            props.catalog.accounts[1] = { ...props.catalog.accounts[1], state: 'private', url: null };
        });

        await expect(page.getByTestId('github-app-private')).toContainText('An owner has to make it public');
        await expect(page.getByTestId('choose-personal-repositories')).toHaveCount(0);
        await expect(page.getByTestId('github-accounts-check')).toBeEnabled();
    });

    test('offers the own account when the main installation is on the account of another person', async ({ yak, page }) => {
        await yak.open('repositories/create', (props) => {
            props.catalog.accounts[0].isPersonal = true;
        });

        await expect(page.getByTestId('choose-personal-repositories')).toBeVisible();
    });

    test('ends the wait by itself, also without a live connection', async ({ yak, page }) => {
        await yak.open('repositories/create', (props) => {
            props.catalog.state = 'refreshing';
        });
        yak.answer('GET', '/repos/create', () => {
            yak.props.catalog.state = 'ready';
        });

        await expect(page.getByTestId('github-accounts-check')).toBeDisabled();
        await page.clock.fastForward(16_000);
        await expect(page.getByTestId('github-accounts-check')).toBeEnabled();
    });

    test('shows the waiting and the failed read', async ({ yak, page }) => {
        await yak.open('repositories/create', (props) => {
            props.catalog.state = 'refreshing';
        });
        await expect(page.getByTestId('github-accounts-check')).toBeDisabled();

        await yak.open('repositories/create', (props) => {
            props.catalog.state = 'unreachable';
        });
        await expect(page.getByTestId('github-accounts-error')).toContainText('GitHub did not answer');
        await expect(page.getByTestId('catalog-rows')).toBeVisible();

        await yak.open('repositories/create', (props) => {
            props.catalog = { state: 'loading', repositories: [], error: null, onYakCount: 0, connect: null, accounts: [] };
        });
        await expect(page.getByTestId('github-accounts-loading')).toBeVisible();
    });
});

test.describe('the setup progress page', () => {
    test('lists each repository with its state and a summary', async ({ yak, page }) => {
        await yak.open('repositories/adding');

        await expect(page.getByTestId('added-title')).toHaveText('4 repositories added');
        await expect(page.getByTestId('setup-summary')).toContainText('1 ready · 1 running · 1 waiting · 1 failed');
        await expect(page.getByTestId('setup-row-acme/sprockets')).toContainText('Waiting, number 1');
        await expect(page.getByTestId('setup-row-acme/legacy-tools')).toContainText('The clone failed: repository not found');
    });

    test('follows a re-run that starts once every repository had settled', async ({ yak, page }) => {
        await yak.open('repositories/adding', (props) => {
            for (const row of props.repositories) {
                row.state = row.state === 'failed' ? 'failed' : 'ready';
            }
        });
        yak.answer('POST', '/repos/acme/legacy-tools/rerun-setup', () => {
            const row = yak.props.repositories.find((candidate: { slug: string }) => candidate.slug === 'acme/legacy-tools');
            row.state = 'waiting';
            row.position = 1;
        });
        await page.clock.fastForward(9000);
        const before = yak.sentTo('GET', '/repos/adding').length;

        await page.getByTestId('rerun-setup-acme/legacy-tools').click();
        await expect(page.getByTestId('setup-row-acme/legacy-tools')).toContainText('Waiting, number 1');
        await page.clock.fastForward(9000);

        await expect.poll(() => yak.sentTo('GET', '/repos/adding').length).toBeGreaterThan(before);
    });

    test('re-runs a failed setup', async ({ yak, page }) => {
        await yak.open('repositories/adding');
        yak.answer('POST', '/repos/acme/legacy-tools/rerun-setup', () => {});

        await page.getByTestId('rerun-setup-acme/legacy-tools').click();

        await yak.waitForSent('POST', '/repos/acme/legacy-tools/rerun-setup');
    });
});
