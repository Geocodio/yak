import { expect, test, type Yak } from '../support/yak.ts';

const detect = (yak: Yak) => yak.answer('GET', '/repos/github-detect', { json: { ciSystem: 'github_actions' } });

test.describe('adding several repositories', () => {
    test('shows skeleton rows while the list loads, then only the active repositories', async ({ yak, page }) => {
        let catalog: unknown;
        let release: () => void = () => {};
        const arrives = new Promise<void>((resolve) => (release = resolve));
        await yak.open(
            'repositories/create',
            (props) => {
                catalog = props.catalog;
                delete props.catalog;
            },
            undefined,
            (saved) => {
                saved.deferredProps = { default: ['catalog'] };
            },
        );
        // The first answer is the page itself; the next one is the deferred reload, and it waits for the check below.
        let answered = 0;
        yak.answer('GET', '/repos/create', async () => {
            if (++answered > 1) {
                await arrives;
                yak.props.catalog = catalog;
            }
        });

        await expect(page.getByTestId('catalog-loading')).toBeVisible();
        release();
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
        await expect(page.getByTestId('selection-summary')).toHaveText('2 repositories selected · PR review on 2 of 2');

        await page.getByTestId('add-row-acme/gadgets').getByRole('switch').first().click();
        await expect(page.getByTestId('selection-summary')).toHaveText('2 repositories selected · PR review on 1 of 2');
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
        await expect(page.getByTestId('selection-summary')).toHaveText('1 repository selected · PR review on 1 of 1');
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

test.describe('the setup progress page', () => {
    test('lists each repository with its state and a summary', async ({ yak, page }) => {
        await yak.open('repositories/adding');

        await expect(page.getByTestId('added-title')).toHaveText('4 repositories added');
        await expect(page.getByTestId('setup-summary')).toContainText('1 ready · 1 running · 1 waiting · 1 failed');
        await expect(page.getByTestId('setup-row-acme/sprockets')).toContainText('Waiting, number 1');
        await expect(page.getByTestId('setup-row-acme/legacy-tools')).toContainText('The clone failed: repository not found');
    });

    test('re-runs a failed setup', async ({ yak, page }) => {
        await yak.open('repositories/adding');
        yak.answer('POST', '/repos/acme/legacy-tools/rerun-setup', () => {});

        await page.getByTestId('rerun-setup-acme/legacy-tools').click();

        await yak.waitForSent('POST', '/repos/acme/legacy-tools/rerun-setup');
    });
});
