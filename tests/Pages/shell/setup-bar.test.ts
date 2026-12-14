import { expect, test } from '../support/yak.ts';

test('a person with nothing set up sees the bar, dismisses it, and it stays dismissed', async ({ yak, page }) => {
    await yak.open('shell/devices');
    await expect(page.getByTestId('setup-bar')).toHaveAttribute('data-state', 'both');

    await page.getByTestId('setup-bar-dismiss').click();
    await expect(page.getByTestId('setup-bar')).toHaveCount(0);

    await page.reload();
    await expect(page.getByTestId('rail-settings')).toBeVisible();
    await expect(page.getByTestId('setup-bar')).toHaveCount(0);
});

test('the bar opens the connect dialog and the Teleport dialog in place', async ({ yak, page }) => {
    await yak.open('shell/devices');

    await page.getByTestId('setup-bar-connect-claude').click();
    await expect(page.getByTestId('account-secret')).toBeVisible();
    await page.getByTestId('account-cancel').click();
    await page.getByTestId('setup-bar-set-up-teleport').click();

    await expect(page.getByTestId('teleport-setup-dialog').getByTestId('teleport-install-command')).toBeVisible();
});

test('an admin without a shared Yak account sees a bar that cannot be dismissed', async ({ yak, page }) => {
    await yak.open('shell/devices', (props) => {
        props.auth.user.isAdmin = true;
        props.setup.needsYakAccount = true;
    });

    await expect(page.getByTestId('setup-bar')).toHaveAttribute('data-state', 'yak-account');
    await expect(page.getByTestId('setup-bar')).toContainText('Yak has no shared Claude account');
    await expect(page.getByTestId('setup-bar-dismiss')).toHaveCount(0);
});

test('nothing is shown once everything is set up', async ({ yak, page }) => {
    await yak.open('shell/devices', (props) => {
        props.setup.hasOwnAccount = true;
        props.setup.hasDevice = true;
    });

    await expect(page.getByTestId('rail-settings')).toBeVisible();
    await expect(page.getByTestId('setup-bar')).toHaveCount(0);
});
