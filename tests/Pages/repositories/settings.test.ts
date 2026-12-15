import { expect, test } from '../support/yak.ts';

const general = 'repositories/settings/general';

test.describe('the .yak files', () => {
    test('shows a setting that a file supplies as locked text, not as a field', async ({ yak, page }) => {
        await yak.open('repositories/settings/general-from-files');

        await expect(page.getByText('From the file', { exact: true })).toBeVisible();
        await expect(page.getByTestId('config-source-description')).toBeVisible();
        await expect(page.getByTestId('yak-config-strip')).toBeVisible();
        await expect(page.getByTestId('repository-description')).toHaveCount(0);
        await expect(page.getByTestId('repository-name')).toBeVisible();
        await expect(page.getByText('3 of 10 settings here come from .yak/config.yml and AGENTS.md')).toBeVisible();
    });

    test('offers to open a config pull request when setup is done and no file exists', async ({ yak, page }) => {
        await yak.open(general);

        await expect(page.getByText('Settings are stored in Yak, not in the repository')).toBeVisible();
        await expect(page.getByTestId('yak-config-migrate')).toBeVisible();
        await expect(page.getByText('Open a config PR')).toBeVisible();
    });

    test('shows a running setup instead of offering a second one', async ({ yak, page }) => {
        await yak.open(general, (props) => {
            props.yakConfig.data.setupStatus = 'running';
            props.yakConfig.data.setupRunUrl = '/repos/acme/site/runs/r3nn1ng1';
        });

        await expect(page.getByText('Setup is running')).toBeVisible();
        await expect(page.getByText('Run setup to create')).toHaveCount(0);
        await expect(page.getByTestId('yak-config-view-setup')).toBeVisible();
    });

    test('opens the running setup from the strip', async ({ yak, page }) => {
        yak.serve('repositories/runs/running');
        await yak.open(general, (props) => {
            props.yakConfig.data.setupStatus = 'running';
            props.yakConfig.data.setupRunUrl = '/repos/acme/site/runs/r3nn1ng1';
        });

        await page.getByTestId('yak-config-view-setup').click();

        await expect(page).toHaveURL(/\/repos\/acme\/site\/runs\/r3nn1ng1$/);
        await expect(page.getByTestId('run-live-log')).toContainText('Installing composer packages');
    });

    test('shows the open config pull request waiting for review', async ({ yak, page }) => {
        await yak.open(general, (props) => {
            props.yakConfig.data.configPullRequest = { number: 1490, title: 'Add Yak config in .yak/', url: 'https://github.com/acme/site/pull/1490' };
        });

        await expect(page.getByText('Config PR waiting for review')).toBeVisible();
        await expect(page.getByText('#1490 Add Yak config in .yak/')).toBeVisible();
        await expect(page.getByTestId('yak-config-migrate')).toHaveCount(0);
    });
});

test('names the shared account when the person has no account of their own', async ({ yak, page }) => {
    await yak.open('repositories/settings/accounts');

    await expect(page.getByText('You have no Claude account yet')).toBeVisible();
    await expect(page.getByText('shared Yak account (Yak Acme)')).toBeVisible();
});

test.describe('the section navigation', () => {
    test('shows the sections and the approval level, and opens Auto-approval', async ({ yak, page }) => {
        yak.serve('repositories/approvals');
        await yak.open(general);

        await expect(page.getByTestId('section-nav')).toBeVisible();
        await expect(page.locator('[data-testid^="section-nav-"]')).toHaveCount(8);
        await expect(page.getByTestId('header-defcon')).toContainText('DEFCON 1 · review only');

        await page.getByTestId('section-nav-approvals').click();

        await expect(page).toHaveURL(/\/repos\/acme\/site\/approvals$/);
        await expect(page.getByTestId('yak-config-strip')).toBeVisible();
    });

    test('asks before leaving Auto-approval with a level that is not saved', async ({ yak, page }) => {
        yak.serve(general);
        await yak.open('repositories/approvals');

        await page.getByTestId('approvals-level-3').click();
        await expect(page.getByTestId('section-nav-approvals').getByLabel('Unsaved changes')).toBeVisible();
        await page.getByTestId('section-nav-general').click();
        await expect(page.getByTestId('leave-guard-confirm')).toBeVisible();
        await page.getByTestId('leave-guard-confirm').click();

        await expect(page).toHaveURL(/\/repos\/acme\/site\/edit$/);
    });
});

test.describe('saving General', () => {
    test('saves the name with the save bar and sends only the fields of that card', async ({ yak, page }) => {
        await yak.open(general);
        yak.answer('PATCH', '/repos/acme/site', () => {
            yak.props.repository.name = 'New name';
        });
        await expect(page.getByTestId('section-save-bar')).toHaveCount(0);

        await page.getByTestId('repository-name').fill('New name');
        await expect(page.getByTestId('section-save-bar')).toBeVisible();
        await page.getByTestId('section-save').click();

        const sent = await yak.waitForSent('PATCH', '/repos/acme/site');
        expect(sent.body).toEqual({ name: 'New name', default_branch: 'main', git_url: expect.any(String), public_site_url: '', sentry_project: '', description: '', agent_instructions: '' });
        await expect(page.getByTestId('section-save-bar')).toHaveCount(0);
    });

    test('asks the browser before leaving with unsaved changes, and stops asking after the save', async ({ yak, page }) => {
        await yak.open(general);
        yak.answer('PATCH', '/repos/acme/site', () => {
            yak.props.repository.name = 'New name';
        });
        const isLeavingPrevented = () => page.evaluate(() => {
            const event = new Event('beforeunload', { cancelable: true });
            window.dispatchEvent(event);

            return event.defaultPrevented;
        });
        expect(await isLeavingPrevented()).toBe(false);

        await page.getByTestId('repository-name').fill('New name');
        await expect(page.getByTestId('section-save-bar')).toBeVisible();
        expect(await isLeavingPrevented()).toBe(true);
        await page.getByTestId('section-save').click();

        await yak.waitForSent('PATCH', '/repos/acme/site');
        await expect(page.getByTestId('section-save-bar')).toHaveCount(0);
        expect(await isLeavingPrevented()).toBe(false);
    });

    test('does not send a setting that a file supplies', async ({ yak, page }) => {
        await yak.open('repositories/settings/general-from-files');

        await page.getByTestId('repository-name').fill('New name');
        await page.getByTestId('section-save').click();

        const sent = await yak.waitForSent('PATCH', '/repos/acme/site');
        expect(sent.body).toMatchObject({ name: 'New name' });
        expect(Object.keys(sent.body)).not.toEqual(expect.arrayContaining(['description']));
        expect(Object.keys(sent.body)).not.toEqual(expect.arrayContaining(['agent_instructions']));
        expect(Object.keys(sent.body)).not.toEqual(expect.arrayContaining(['public_site_url']));
    });

    test('saves the default repository switch at once, without the save bar', async ({ yak, page }) => {
        await yak.open(general);

        await page.getByRole('switch', { name: 'Default repository' }).click();

        const sent = await yak.waitForSent('PATCH', '/repos/acme/site');
        expect(sent.body).toEqual({ is_default: true });
        await expect(page.getByTestId('section-save-bar')).toHaveCount(0);
    });

    test('keeps the .yak strip up while a switch saves', async ({ yak, page }) => {
        await yak.open(general);
        await expect(page.getByTestId('yak-config-strip')).toBeVisible();
        await page.evaluate(() => {
            const seen = window as unknown as { sawStripLoading: boolean };
            seen.sawStripLoading = false;
            new MutationObserver(() => {
                if (document.querySelector('[data-testid="yak-config-strip-loading"]')) {
                    seen.sawStripLoading = true;
                }
            }).observe(document.body, { subtree: true, childList: true });
        });

        await page.getByRole('switch', { name: 'Default repository' }).click();
        await yak.waitForSent('PATCH', '/repos/acme/site');

        await expect(page.getByTestId('yak-config-strip')).toBeVisible();
        expect(await page.evaluate(() => (window as unknown as { sawStripLoading: boolean }).sawStripLoading)).toBe(false);
    });

    test('puts a switch back and says so when the save fails', async ({ yak, page }) => {
        await yak.open(general);
        yak.answer('PATCH', '/repos/acme/site', { status: 500, json: { message: 'boom' } });
        const toggle = page.getByRole('switch', { name: 'Default repository' });

        await toggle.click();

        await expect(page.getByRole('alert')).toContainText('Something went wrong on the server.');
        await expect(toggle).toHaveAttribute('aria-checked', 'false');
    });
});

test.describe('leaving a page with changes', () => {
    test('asks before leaving General with a change, and goes on when told to', async ({ yak, page }) => {
        yak.serve('repositories/settings/review');
        await yak.open(general);

        await page.getByTestId('repository-name').fill('Changed');
        await expect(page.getByTestId('section-nav-general').getByLabel('Unsaved changes')).toBeVisible();
        await page.getByTestId('section-nav-review').click();
        await expect(page.getByText('Leave without saving?')).toBeVisible();
        await page.getByTestId('leave-guard-confirm').click();

        await expect(page).toHaveURL(/\/repos\/acme\/site\/settings\/review$/);
    });

    test('stays on the page with the edits when the dialog is cancelled', async ({ yak, page }) => {
        yak.serve('repositories/settings/review');
        await yak.open(general);

        await page.getByTestId('repository-name').fill('Changed');
        await page.getByTestId('section-nav-review').click();
        await expect(page.getByText('Leave without saving?')).toBeVisible();
        await page.getByRole('button', { name: 'Cancel' }).click();

        await expect(page.getByText('Leave without saving?')).toHaveCount(0);
        await expect(page).toHaveURL(/\/repos\/acme\/site\/edit$/);
        await expect(page.getByTestId('repository-name')).toHaveValue('Changed');
    });

    test('does not ask right after saving', async ({ yak, page }) => {
        yak.serve('repositories/settings/review');
        await yak.open(general);

        await page.getByTestId('repository-name').fill('Changed');
        await page.getByTestId('section-save').click();
        await expect(page.getByTestId('section-save-bar')).toHaveCount(0);
        await page.getByTestId('section-nav-review').click();

        await expect(page).toHaveURL(/\/repos\/acme\/site\/settings\/review$/);
        await expect(page.getByText('Leave without saving?')).toHaveCount(0);
    });
});

test.describe('PR review', () => {
    test('turns PR review on without the open pull requests when the box is unticked', async ({ yak, page }) => {
        await yak.open('repositories/settings/review');

        await page.getByRole('switch', { name: 'Review pull requests' }).click();
        await page.getByTestId('review-open-prs-checkbox').click();
        await page.getByTestId('review-turn-on-confirm').click();

        const sent = await yak.waitForSent('PATCH', '/repos/acme/site');
        expect(sent.body).toEqual({ pr_review_enabled: true, apply_to_open_prs: false });
    });

    test('also asks for the open pull requests when the box stays ticked', async ({ yak, page }) => {
        await yak.open('repositories/settings/review');

        await page.getByRole('switch', { name: 'Review pull requests' }).click();
        await page.getByTestId('review-turn-on-confirm').click();

        const sent = await yak.waitForSent('PATCH', '/repos/acme/site');
        expect(sent.body).toEqual({ pr_review_enabled: true, apply_to_open_prs: true });
    });

    test('links to the concerns prompt', async ({ yak, page }) => {
        await yak.open('repositories/settings/review');

        await expect(page.getByRole('link', { name: 'Edit concerns prompt' })).toHaveAttribute('href', '/prompts/tasks-risk-profile');
    });
});

const review = 'repositories/settings/review';

function actionRun(kind: string, status: 'pending' | 'done' | 'failed', message: string | null, result: Record<string, unknown> | null = null) {
    return { id: 1, kind, status, message, result, startedAt: new Date().toISOString(), finishedAt: status === 'pending' ? null : new Date().toISOString() };
}

test.describe('the actions of a repository that run in the background', () => {
    const enableReview = (run: ReturnType<typeof actionRun>) => (props: Record<string, any>) => {
        props.repository.prReviewEnabled = true;
        props.actionRuns = { 'review-open-prs': run };
    };

    test('shows review open PRs while it is pending', async ({ yak, page }) => {
        await yak.open(review, enableReview(actionRun('review-open-prs', 'pending', null)));

        await expect(page.getByTestId('review-open-prs')).toBeDisabled();
        await expect(page.getByTestId('pending-action')).toContainText('Listing open pull requests on GitHub');
    });

    test('shows what review open PRs queued, with a link', async ({ yak, page }) => {
        await yak.open(review, enableReview(actionRun('review-open-prs', 'done', null, { message: 'Queued reviews for 3 open PRs.', link: { label: 'See reviews in progress', href: '/pr-reviews' } })));

        await expect(page.getByTestId('review-open-prs-done')).toContainText('Queued reviews for 3 open PRs.');
        await expect(page.getByRole('link', { name: 'See reviews in progress' })).toBeVisible();
    });

    test('says why review open PRs failed and retries', async ({ yak, page }) => {
        await yak.open(review, enableReview(actionRun('review-open-prs', 'failed', 'Could not list open pull requests on GitHub. Try again.')));

        await expect(page.getByTestId('job-failure')).toContainText('Could not list open pull requests on GitHub. Try again.');
        yak.answer('POST', '/repos/acme/site/review-open-prs', () => {});
        await page.getByTestId('job-failure').getByRole('button', { name: 'Retry' }).click();
        await yak.waitForSent('POST', '/repos/acme/site/review-open-prs');
    });

    test('shows the config pull request while it is opening, when it is open and when it failed', async ({ yak, page }) => {
        await yak.open(general, (props) => {
            props.actionRuns = { 'migrate-config': actionRun('migrate-config', 'pending', null) };
        });
        await expect(page.getByTestId('pending-action')).toContainText('Writing .yak/config.yml');

        await yak.open(general, (props) => {
            props.actionRuns = { 'migrate-config': actionRun('migrate-config', 'done', null, { number: 12, url: 'https://github.com/acme/site/pull/12', created: true }) };
        });
        await expect(page.getByTestId('yak-config-migrate-pr')).toContainText('Review PR #12');
        await expect(page.getByText('Yak keeps using its stored settings until it is merged.')).toBeVisible();

        await yak.open(general, (props) => {
            props.actionRuns = { 'migrate-config': actionRun('migrate-config', 'failed', 'GitHub refused the branch.') };
        });
        await expect(page.getByTestId('job-failure')).toContainText('GitHub refused the branch.');
    });
});
