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
        await expect(page.getByText('Admins only')).toBeVisible();
        await expect(page.getByTestId('add-yak-account')).toHaveCount(0);
    });

    test('offers an admin without a Yak account one button to add it', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts-empty');

        await expect(page.getByText('No Yak account yet')).toBeVisible();
        await expect(page.getByTestId('add-yak-account')).toHaveCount(1);
    });

    test('puts the button to add a Yak account in the header once there is one', async ({ yak, page }) => {
        await yak.open('settings/claude-accounts');

        await expect(page.getByText('Yak Acme')).toBeVisible();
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
