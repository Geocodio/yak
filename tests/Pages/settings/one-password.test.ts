import { expect, test } from '../support/yak.ts';

const run = { id: 1, kind: 'one-password.check', message: null, result: null, startedAt: '2026-01-01T00:00:00Z', finishedAt: null };

test('connects a vault with a token', async ({ page, yak }) => {
    await yak.open('settings/one-password-new');
    await expect(page.getByTestId('one-password-connect')).toBeDisabled();
    await page.getByTestId('one-password-token').fill('ops_abc');
    await page.getByTestId('one-password-connect').click();
    expect((await yak.waitForSent('POST', '/settings/1password')).body).toEqual({ token: 'ops_abc' });
});

test('shows the check, and why a token was refused', async ({ page, yak }) => {
    await yak.open('settings/one-password-new', (props) => { props.userActionRuns = { 'one-password.check': { ...run, status: 'pending' } }; });
    await expect(page.getByTestId('pending-action')).toContainText('Asking 1Password');
    await expect(page.getByTestId('one-password-form')).toHaveCount(0);

    await yak.open('settings/one-password-new', (props) => { props.userActionRuns = { 'one-password.check': { ...run, status: 'failed', message: 'This token reaches 3 vaults.' } }; });
    await expect(page.getByTestId('one-password-failure')).toContainText('reaches 3 vaults');
    await expect(page.getByTestId('one-password-form')).toBeVisible();
});

test('checks, replaces and removes a vault', async ({ page, yak }) => {
    await yak.open('settings/one-password');
    await expect(page.getByTestId('one-password-vault')).toContainText('Works');
    await page.getByTestId('one-password-check').click();
    await yak.waitForSent('POST', '/settings/1password/check');
    await page.getByRole('button', { name: 'Replace' }).click();
    await expect(page.getByTestId('one-password-form')).toBeVisible();
    await page.getByTestId('one-password-remove').click();
    await page.getByRole('alertdialog').or(page.getByRole('dialog')).getByRole('button', { name: 'Remove' }).click();
    await yak.waitForSent('DELETE', '/settings/1password');
});

test('asks for a new token when 1Password refused the old one', async ({ page, yak }) => {
    await yak.open('settings/one-password', (props) => { props.vault.isBroken = true; });
    await expect(page.getByTestId('one-password-vault')).toContainText('Needs a new token');
    await expect(page.getByTestId('one-password-form')).toBeVisible();
});
