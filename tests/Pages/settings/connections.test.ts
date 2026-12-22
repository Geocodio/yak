import { expect, test } from '../support/yak.ts';

type Connection = { id: string; slug: string; access: string; personIds: number[] };

test.describe('the connections of a team', () => {
    test('lists the servers outside connections once they are read', async ({ yak, page }) => {
        await yak.open('settings/connections');

        await expect(page.getByTestId('legacy-servers-fetched')).toHaveAttribute('data-state', 'ready');
        await expect(page.getByText('playwright').first()).toBeVisible();
    });

    test('shows a skeleton while the servers are being read, and a retry when they cannot be', async ({ yak, page }) => {
        await yak.open('settings/connections', (props) => { props.legacyServers = { state: 'loading', data: null, updatedAt: null, error: null }; });
        await expect(page.getByTestId('legacy-servers-fetched')).toHaveAttribute('data-state', 'loading');

        await yak.open('settings/connections', (props) => { props.legacyServers = { state: 'unreachable', data: null, updatedAt: null, error: 'No answer.' }; });
        await expect(page.getByTestId('legacy-servers-fetched')).toHaveAttribute('data-state', 'unreachable');
        await expect(page.getByText('Could not reach the Claude command line tool.')).toBeVisible();
    });

    test('keeps the telemetry row in the list, with no address to edit', async ({ yak, page }) => {
        const telemetry = (status: string, lastError: string | null) => (props: Record<string, any>) => {
            Object.assign(props.connections.find((each: Connection) => each.slug === 'analytics') as Connection, { name: 'Yak telemetry', kind: 'telemetry', url: null, auth: 'none', accountMode: 'shared', canSignIn: false, canSignOut: false, canManage: true, isActive: status !== 'off', status, lastError });
        };

        await yak.open('settings/connections', telemetry('off', null));
        const row = page.getByTestId('connection-analytics');
        await row.getByTestId('connection-toggle-analytics').click();
        await expect(row.getByRole('button', { name: 'Turn on' })).toBeVisible();
        await expect(row.getByRole('button', { name: 'Check connection' })).toBeVisible();
        await expect(row.getByRole('button', { name: 'Edit' })).toHaveCount(0);
        await expect(row.getByRole('button', { name: 'Remove' })).toHaveCount(0);

        await yak.open('settings/connections', telemetry('broken', 'Yak telemetry: the metrics store did not answer.'));
        await row.getByTestId('connection-toggle-analytics').click();
        await expect(row.getByText('Yak telemetry: the metrics store did not answer.')).toBeVisible();
    });

    test('asks who may use a connection when the access changes to chosen people', async ({ yak, page }) => {
        await yak.open('settings/connections');
        const connection = yak.props.connections.find((each: Connection) => each.slug === 'analytics') as Connection;
        yak.answer('PATCH', `/settings/connections/${connection.id}`, (sent) => {
            Object.assign(connection, { access: sent.body.access ?? connection.access, personIds: sent.body.user_ids ?? connection.personIds });
        });

        await page.getByTestId('connection-toggle-analytics').click();
        await page.getByRole('button', { name: 'Chosen people' }).first().click();
        await expect(page.getByRole('dialog')).toContainText('Who may use Analytics');
        await page.getByRole('dialog').getByText('Priya Shah').click();
        await page.getByTestId('connection-people-save').click();

        await yak.waitForSent('PATCH', `/settings/connections/${connection.id}`, 2);
        expect(yak.sentTo('PATCH', `/settings/connections/${connection.id}`).map((sent) => sent.body)).toEqual([{ access: 'chosen' }, { user_ids: [2] }]);
        await expect(page.getByRole('dialog')).toHaveCount(0);
    });

    test('shows a member the settings without the controls to change them', async ({ yak, page }) => {
        await yak.open('settings/connections-member');

        await page.getByTestId('connection-toggle-analytics').click();
        await expect(page.getByText('Who may use it', { exact: true })).toBeVisible();
        await expect(page.getByTestId('connection-add')).toHaveCount(0);
        await expect(page.locator('[role="switch"]')).toHaveCount(0);
    });
});

test.describe('signing in from the Mac app', () => {
    test('waits while the browser signs in, and closes once the row is signed in', async ({ yak, page }) => {
        let signInOpens = 0;
        // The Mac app hands the service's sign-in page to the browser, so the page itself never leaves; a 204 keeps it here too.
        await page.route('**/sign-in', (route) => { signInOpens += 1; return route.fulfill({ status: 204 }); });
        await yak.open('settings/connections', (props) => {
            props.isDesktopSession = true;
            Object.assign(props.connections.find((each: Connection) => each.slug === 'analytics') as Connection, { auth: 'oauth', status: 'needs_sign_in', canSignIn: true, isSignedIn: false });
        });

        await page.getByTestId('connection-sign-in-analytics').click();
        await expect(page.getByTestId('connection-sign-in-waiting')).toBeVisible();
        await expect(page.getByRole('dialog')).toContainText('Sign in to Analytics in your browser');
        await expect.poll(() => signInOpens).toBe(1);

        await page.getByTestId('connection-sign-in-again').click();
        await expect.poll(() => signInOpens).toBe(2);
        await expect(page.getByTestId('connection-sign-in-waiting')).toBeVisible();

        Object.assign(yak.props.connections.find((each: Connection) => each.slug === 'analytics') as Connection, { status: 'works', isSignedIn: true });
        await expect(page.getByRole('dialog')).toHaveCount(0);
    });

    test('waits for the sign-in of a connection it just added', async ({ yak, page }) => {
        await page.route('**/sign-in', (route) => route.fulfill({ status: 204 }));
        await yak.open('settings/connections', (props) => { props.isDesktopSession = true; });
        const analytics = yak.props.connections.find((each: Connection) => each.slug === 'analytics') as Connection;
        yak.answer('POST', '/settings/connections', () => {
            yak.props.connections.push({ ...analytics, id: 'sentry01', slug: 'sentry', name: 'Sentry', auth: 'oauth', accountMode: 'personal', status: 'needs_sign_in', canSignIn: true, isSignedIn: false });
        });

        await page.getByTestId('connection-add').click();
        await page.getByTestId('connection-name').fill('Sentry');
        await page.getByTestId('connection-url').fill('https://mcp.sentry.dev/mcp');
        await page.getByTestId('connection-save').click();

        await expect(page.getByRole('dialog')).toContainText('Sign in to Sentry in your browser');
        await expect(page.getByTestId('connection-sign-in-waiting')).toBeVisible();
    });
});

test('explains who may use a new connection and whose account it uses', async ({ yak, page }) => {
    await yak.open('settings/connections');
    await page.getByTestId('connection-add').click();

    await expect(page.getByTestId('connection-account-hint')).toHaveText('You sign in now. Everyone else signs in with their own account the first time a thread needs it.');
    await expect(page.getByTestId('connection-access-hint')).toHaveText('All people in Yak, and all automations.');
    await page.getByRole('dialog').getByRole('button', { name: 'Chosen people' }).click();
    await expect(page.getByTestId('connection-access-hint')).toHaveText('Only the people you pick. Others do not see it.');
    await page.getByRole('dialog').getByRole('button', { name: 'One shared account' }).click();
    await expect(page.getByTestId('connection-account-hint')).toHaveText('Yak uses your account for everybody who may use it.');
});
