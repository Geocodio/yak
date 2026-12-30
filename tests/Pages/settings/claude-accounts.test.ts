import { expect, test } from '../support/yak.ts';

const accountsUrl = '/settings/claude-accounts';
const connected = { name: 'Personal', kind: 'setup_token', defaultModel: 'opus', defaultEffort: null, expiresAt: null };

/** What the server answers once the key check job was queued: the flash names the run, and the run rides along. */
function checkRun(yak: { props: any }, id: number, status: 'pending' | 'done' | 'failed', extra: { message?: string; result?: object } = {}) {
    const kind = `claude-account.validate:${id}`;
    yak.props.flash = { success: null, error: null, link: null, claudeAccountRunKind: kind };
    yak.props.userActionRuns = { [kind]: { id, kind, status, message: extra.message ?? null, result: extra.result ?? null, startedAt: new Date().toISOString(), finishedAt: status === 'pending' ? null : new Date().toISOString() } };
}

test.describe('the Claude accounts of a person', () => {
    test('shows a member the shared account and no button to add one', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-member');

        await expect(page.getByTestId('no-accounts')).toContainText('your tasks run on the shared Yak account, Yak Acme.');
        await expect(page.getByTestId('system-accounts').getByText('Shared')).toBeVisible();
        await expect(page.getByRole('button', { name: 'More actions for Yak Acme' })).toHaveCount(0);
        await expect(page.getByTestId('add-yak-account')).toHaveCount(0);
    });

    test('offers an admin without a Yak account one button to add it', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-empty');

        await expect(page.getByText('No shared account yet')).toBeVisible();
        await expect(page.getByTestId('add-yak-account')).toHaveCount(1);
    });

    test('puts the button to add a Yak account in the header once there is one', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts');

        await expect(page.getByTestId('system-accounts')).toContainText('Yak Acme');
        await expect(page.getByTestId('add-yak-account')).toHaveCount(1);
    });

    test('links to the Usage page to see each account against its limits', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts');

        await expect(page.getByTestId('usage-link')).toHaveAttribute('href', '/usage');
    });

    test('connects a pasted token that has a line break and shows the connected state', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-member');
        yak.answer('POST', accountsUrl, () => {
            checkRun(yak, 7, 'done', { result: { connectedAccount: connected, isReplacement: false } });
        });
        const token = `sk-ant-oat01-${'a'.repeat(20)}\n${'b'.repeat(20)}`;

        await page.getByRole('button', { name: 'Use your Claude subscription' }).click();
        await page.getByTestId('account-secret').fill(token);
        await expect(page.getByText('Setup token. It works for one year')).toBeVisible();
        await page.getByTestId('account-save').click();

        expect((await yak.waitForSent('POST', accountsUrl)).body).toMatchObject({ secret: `sk-ant-oat01-${'a'.repeat(20)}${'b'.repeat(20)}`, name: 'Personal', is_system: false });
        await expect(page.getByTestId('account-connected')).toContainText('Claude account connected');
    });

    test('offers Teleport after a personal account and not after a Yak account', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-empty');
        yak.answer('POST', accountsUrl, () => {
            const id = 20 + yak.sentTo('POST', accountsUrl).length;
            checkRun(yak, id, 'done', { result: { connectedAccount: connected, isReplacement: false } });
        });

        await page.getByRole('button', { name: 'Use an API key' }).click();
        await page.getByTestId('account-secret').fill(`sk-ant-api03-${'a'.repeat(30)}`);
        await page.getByTestId('account-name').fill('Mine');
        await page.getByTestId('account-save').click();
        await expect(page.getByTestId('account-connected')).toBeVisible();
        await expect(page.getByTestId('connected-set-up-teleport')).toBeVisible();
        await page.getByTestId('account-connected-done').click();

        await page.getByTestId('add-yak-account').click();
        await page.getByTestId('account-secret').fill(`sk-ant-api03-${'c'.repeat(30)}`);
        await page.getByTestId('account-save').click();
        await expect(page.getByTestId('account-connected')).toBeVisible();
        await expect(page.getByTestId('connected-set-up-teleport')).toHaveCount(0);
        expect((await yak.waitForSent('POST', accountsUrl, 2)).body).toMatchObject({ is_system: true });
    });

    test('shows the key check while it runs and the reason when Claude rejects the key', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-empty');
        yak.answer('POST', accountsUrl, () => {
            checkRun(yak, 8, 'pending');
        });

        await page.getByRole('button', { name: 'Use an API key' }).click();
        await page.getByTestId('account-secret').fill(`sk-ant-api03-${'a'.repeat(30)}`);
        await page.getByTestId('account-name').fill('Mine');
        await page.getByTestId('account-save').click();
        await expect(page.getByText(/Checking with Claude/)).toBeVisible();

        checkRun(yak, 8, 'failed', { message: 'Claude rejected this token (401).' });
        await page.clock.runFor(16_000);
        await expect(page.getByText('Claude rejected this token (401).')).toBeVisible();
    });
});

test.describe('the routing of Claude accounts', () => {
    const routesUrl = `${accountsUrl}/routes`;
    const [SHARED, WORK, PERSONAL] = [1, 2, 3];

    test('routes one kind of work of one repository, says so and takes it back', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-routing');
        const cell = page.getByTestId('route-acme/web-reviews');
        yak.answer('PUT', routesUrl, ({ body }: any) => {
            const row = yak.props.routing.repositories.find((repository: any) => repository.slug === 'acme/web');
            const chosen = body.routes[0].claude_account_id;
            row.cells.reviews = { accountId: chosen ?? SHARED, routeId: chosen };
        });

        await cell.click();
        await page.getByRole('menuitem', { name: /^Work/ }).or(page.getByRole('menuitemradio', { name: /^Work/ })).or(page.getByRole('menuitemcheckbox', { name: /^Work/ })).click();

        await expect(cell).toHaveAccessibleName('acme/web, Yak checks: Work');
        expect((await yak.waitForSent('PUT', routesUrl)).body).toEqual({ routes: [{ repo: 'acme/web', work: 'reviews', claude_account_id: WORK }] });

        await page.getByRole('button', { name: 'Undo' }).click();
        expect((await yak.waitForSent('PUT', routesUrl, 2)).body).toEqual({ routes: [{ repo: 'acme/web', work: 'reviews', claude_account_id: null }] });
        await expect(cell).toHaveAccessibleName('acme/web, Yak checks: Yak Acme');
    });

    test('places an account with a click on its card and then on the work', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-routing');

        await page.getByTestId(`arm-${WORK}`).click();
        await expect(page.getByTestId('placing')).toContainText('Click the work to run on Work');
        await page.getByTestId('route-acme/docs-observations').click();
        await page.getByTestId('route-*-setup').click();

        await yak.waitForSent('PUT', routesUrl, 2);
        expect(yak.sentTo('PUT', routesUrl).map((sent) => sent.body)).toEqual([
            { routes: [{ repo: 'acme/docs', work: 'observations', claude_account_id: WORK }] },
            { routes: [{ repo: '*', work: 'setup', claude_account_id: WORK }] },
        ]);

        await page.getByRole('button', { name: 'Done' }).click();
        await expect(page.getByTestId('placing')).toHaveCount(0);
    });

    test('puts the old account back when the server refuses the route', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-routing');
        yak.answer('PUT', routesUrl, () => {
            yak.props.errors = { 'routes.0.claude_account_id': 'Pick an account that works.' };
        });

        await page.getByTestId(`arm-${WORK}`).click();
        await page.getByTestId('route-acme/web-setup').click();

        await expect(page.getByText('Pick an account that works.').first()).toBeVisible();
        await expect(page.getByTestId('route-acme/web-setup')).toHaveAccessibleName('acme/web, Setup: Yak Acme');
    });

    test('says what stopped, lets the shared account stand in, and then runs the stopped reviews', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-routing');
        const banner = page.getByTestId(`stop-banner-${PERSONAL}`);
        const standInUrl = `${accountsUrl}/${PERSONAL}/stand-in`;
        yak.answer('POST', standInUrl, () => {
            yak.props.routing.accounts.find((account: any) => account.id === PERSONAL).standIn = { accountId: SHARED, until: '2026-03-07T09:30:00+00:00' };
        });

        await expect(banner).toContainText('Personal reached its weekly limit');
        await expect(banner).toContainText('acme/app · 2 Yak checks stopped · resets');
        await expect(banner.getByRole('button', { name: 'Run 2 Yak checks' })).toHaveCount(0);

        await banner.getByRole('button', { name: 'Use Yak Acme until the reset' }).click();
        await expect(banner).toContainText('Yak Acme runs the team work of Personal until');
        await expect(page.getByTestId('route-acme/app-reviews')).toHaveAccessibleName(/Yak checks: Yak Acme, Until/);

        await banner.getByRole('button', { name: 'Run 2 Yak checks' }).click();
        await yak.waitForSent('POST', `${accountsUrl}/${PERSONAL}/stopped-reviews`);
        await expect(banner.getByRole('button', { name: 'Run 2 Yak checks' })).toHaveCount(0);
    });

    test('moves every stopped route to another account in one step', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-routing');

        await page.getByTestId(`stop-banner-${PERSONAL}`).getByRole('button', { name: 'Change account' }).click();
        await page.getByRole('menuitem', { name: 'Work' }).click();

        expect((await yak.waitForSent('PUT', routesUrl)).body).toEqual({ routes: [
            { repo: 'acme/app', work: 'reviews', claude_account_id: WORK },
            { repo: 'acme/app', work: 'observations', claude_account_id: WORK },
        ] });
    });

    test('lets a member change only their own threads', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-routing', (props) => {
            props.routing.canRouteTeamWork = false;
        });

        await expect(page.getByTestId('route-acme/web-reviews')).toBeDisabled();
        await expect(page.getByTestId('route-acme/web-threads')).toBeEnabled();
    });

    test('finds a repository', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-routing');

        await page.getByTestId('find-repository').fill('DOCS');
        await expect(page.getByTestId('route-row-acme/docs')).toBeVisible();
        await expect(page.getByTestId('route-row-acme/web')).toHaveCount(0);
        await page.getByTestId('find-repository').fill('nothing');
        await expect(page.getByText('No repository matches "nothing"')).toBeVisible();
    });
});

test.describe('the fallback Claude account', () => {
    const fallbackUrl = `${accountsUrl}/fallback`;
    const [MAIN, BACKUP, RESEARCH] = [1, 2, 3];

    test('shows what it covers, and hands the work back when a person stops it', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-fallback');
        const banner = page.getByTestId(`stop-banner-${MAIN}`);
        yak.answer('DELETE', `${accountsUrl}/${MAIN}/stand-in`, () => {
            yak.props.routing.accounts.find((account: any) => account.id === MAIN).standIn = null;
        });

        await expect(banner).toContainText('Yak Acme reached its weekly limit. New team work runs on Yak Backup.');
        await expect(banner).toContainText('3 threads that already started wait for that time');
        await expect(page.getByTestId('fallback-status')).toHaveAttribute('data-status', 'covering');
        await expect(page.getByTestId(`fallback-cover-${MAIN}`)).toContainText('Back in 2 d 4 h');
        await expect(page.getByTestId(`account-${MAIN}-cover`)).toContainText('Team work on Yak Backup until');

        await banner.getByRole('button', { name: 'Stop using Yak Backup' }).click();

        await expect(banner).toContainText('Yak Acme reached its weekly limit');
        await expect(banner.getByRole('button', { name: 'Use Yak Backup until the reset' })).toBeVisible();
        await expect(page.getByTestId('fallback-status')).toHaveAttribute('data-status', 'standingBy');
    });

    test('saves another account as the fallback and takes it back', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-fallback');
        yak.answer('PUT', fallbackUrl, ({ body }: any) => {
            yak.props.routing.fallbackAccountId = body.account_id;
        });

        await page.getByTestId('fallback-picker').click();
        await page.getByTestId(`fallback-choice-${RESEARCH}`).click();

        expect((await yak.waitForSent('PUT', fallbackUrl)).body).toEqual({ account_id: RESEARCH });
        await expect(page.getByText('Yak Research is the fallback')).toBeVisible();

        await page.getByLabel('Notifications').getByRole('button', { name: 'Undo' }).click();
        expect((await yak.waitForSent('PUT', fallbackUrl, 2)).body).toEqual({ account_id: BACKUP });
    });

    test('says why the server refused a fallback', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-fallback');
        yak.answer('PUT', fallbackUrl, () => {
            yak.props.errors = { account_id: 'Yak Research can\'t be the fallback: it needs a new secret. Replace the secret, then pick it again.' };
        });

        await page.getByTestId('fallback-picker').click();
        await page.getByTestId(`fallback-choice-${RESEARCH}`).click();

        await expect(page.getByTestId('fallback-error')).toContainText('it needs a new secret');
        await expect(page.getByTestId('fallback-picker')).toContainText('Yak Backup');
    });

    test('is off until an admin picks one, and a member only reads it', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-fallback', (props) => {
            props.routing.canRouteTeamWork = false;
            props.routing.fallbackAccountId = null;
        });

        await expect(page.getByTestId('fallback-readonly')).toContainText('Off');
        await expect(page.getByTestId('fallback-picker')).toHaveCount(0);
    });

    test('takes one of the admin\'s own accounts, and says what runs on it', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-routing');
        const work = yak.props.routing.accounts.find((account: any) => account.name === 'Work');
        yak.answer('PUT', fallbackUrl, ({ body }: any) => {
            yak.props.routing.fallbackAccountId = body.account_id;
        });

        await page.getByTestId('fallback-picker').click();
        await expect(page.getByRole('menu')).toContainText('Yak Acme (shared)');
        await page.getByTestId(`fallback-choice-${work.id}`).click();

        expect((await yak.waitForSent('PUT', fallbackUrl)).body).toEqual({ account_id: work.id });
        await expect(page.getByTestId('fallback-status')).toContainText('New threads of teammates never do');
    });

    test('names only the owner of another admin\'s account, and offers no undo for it', async ({ yak, page }) => {
        const JANES = 9;
        await yak.open('settings/claude-accounts-fallback', (props) => {
            props.routing.accounts.push({ ...props.routing.accounts[0], id: JANES, name: 'Jane\'s account', isShared: false, isMine: false, canManage: false, fiveHour: null, weekly: null, stop: null, standIn: null });
            props.routing.accounts.forEach((account: any) => (account.standIn = null));
            props.routing.fallbackAccountId = JANES;
        });
        yak.answer('PUT', fallbackUrl, ({ body }: any) => {
            yak.props.routing.fallbackAccountId = body.account_id;
        });

        await expect(page.getByTestId('fallback-picker')).toContainText('Jane\'s account');
        await page.getByTestId('fallback-picker').click();
        await expect(page.getByTestId(`fallback-choice-${JANES}`)).toHaveCount(0);
        await page.getByTestId('fallback-off').click();

        await expect(page.getByText('The fallback is off')).toBeVisible();
        await expect(page.getByLabel('Notifications').getByRole('button', { name: 'Undo' })).toHaveCount(0);
    });

    test('asks for another account while there is only one', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts', (props) => {
            props.routing.accounts = props.routing.accounts.filter((account: any) => account.isShared);
        });

        await expect(page.getByTestId('fallback')).toContainText('Add another account, your own or a shared one, to use it as a fallback.');
        await page.getByTestId('fallback-add-account').click();
        await expect(page.getByTestId('account-secret')).toBeVisible();
    });
});

test('an arrow key takes the focus to the next effort before the account is saved', async ({ yak, page }) => {
    await yak.open('settings/claude-accounts');
    let release = (): void => undefined;
    const held = new Promise<void>((resolve) => { release = resolve; });
    yak.answer('PATCH', /^\/settings\/claude-accounts\/\d+$/, async () => held);
    await page.getByTestId(/^account-row-model-\d+$/).first().click();
    const checked = page.getByRole('radio', { checked: true });
    await checked.focus();
    const start = await checked.getAttribute('data-testid');
    await page.keyboard.press('ArrowRight');

    await yak.waitForSent('PATCH', /^\/settings\/claude-accounts\/\d+$/);
    await expect(checked).toHaveAttribute('data-testid', start!);
    await expect(page.locator(`[data-testid="${start}"] + [role="radio"]`)).toBeFocused();

    // A second press goes on from there, not from the level that is still saved.
    await page.keyboard.press('ArrowRight');
    await expect(page.locator(`[data-testid="${start}"] + [role="radio"] + [role="radio"]`)).toBeFocused();
    expect((await yak.waitForSent('PATCH', /^\/settings\/claude-accounts\/\d+$/, 2)).body).toMatchObject({ default_effort: 'medium' });
    release();
});
