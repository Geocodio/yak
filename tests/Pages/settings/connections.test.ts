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
