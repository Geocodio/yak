import { expect, test } from '../support/yak.ts';

const saved = 'settings/dataset-logins';
const path = '/settings/dataset-logins';

test.describe('the dataset logins', () => {
    test('adds a login, and shows what is wrong with the name first', async ({ yak, page }) => {
        await yak.open(saved);
        yak.answer('POST', path, (sent) => { yak.props.errors = sent.body.name === 'NEW_TOKEN' ? {} : { name: 'Use capital letters.' }; });

        await page.getByTestId('dataset-login-add').click();
        await page.getByTestId('dataset-login-name').fill('new token');
        await page.getByTestId('dataset-login-value').fill('hunter22');
        await page.getByTestId('dataset-login-save').click();
        await expect(page.getByRole('dialog')).toContainText('Use capital letters.');

        await page.getByTestId('dataset-login-name').fill('NEW_TOKEN');
        await page.getByTestId('dataset-login-save').click();

        await expect(page.getByRole('dialog')).toHaveCount(0);
        expect(yak.sentTo('POST', path).at(-1)?.body).toEqual({ name: 'NEW_TOKEN', secret: 'hunter22' });
    });

    test('opens on the login that a dataset waits for', async ({ yak, page }) => {
        await yak.open(saved, (props) => { props.opened = 'STORE_PASSWORD'; });
        yak.answer('POST', path, () => undefined);

        await expect(page.getByRole('dialog')).toContainText('Add a value for STORE_PASSWORD');
        await page.getByTestId('dataset-login-value').fill('hunter22');
        await page.getByTestId('dataset-login-save').click();

        expect((await yak.waitForSent('POST', path)).body).toEqual({ name: 'STORE_PASSWORD', secret: 'hunter22' });
    });

    test('replaces a value without ever filling in the old one', async ({ yak, page }) => {
        await yak.open(saved);
        yak.answer('PATCH', `${path}/1`, () => undefined);

        await page.getByTestId('dataset-login-edit-STORE_USERNAME').click();
        await expect(page.getByTestId('dataset-login-value')).toHaveValue('');
        await page.getByTestId('dataset-login-value').fill('second');
        await page.getByTestId('dataset-login-save').click();
        expect((await yak.waitForSent('PATCH', `${path}/1`)).body).toMatchObject({ secret: 'second' });
        await expect(page.getByRole('dialog')).toHaveCount(0);

        await page.getByTestId('dataset-login-edit-STORE_USERNAME').click();
        await expect(page.getByTestId('dataset-login-value')).toHaveValue('');
    });

    test('lets an admin replace or remove a saved login that Yak can no longer read', async ({ yak, page }) => {
        await yak.open(saved, (props) => { props.logins.find((login: { name: string }) => login.name === 'STORE_USERNAME').state = 'missing'; });

        await expect(page.getByTestId('dataset-login-STORE_USERNAME')).toContainText('No value');
        await expect(page.getByTestId('dataset-login-remove-STORE_USERNAME')).toBeVisible();
        await page.getByTestId('dataset-login-edit-STORE_USERNAME').click();
        await expect(page.getByRole('dialog')).toContainText('Replace the value of STORE_USERNAME');
    });

    test('moves a value from the server without asking for it', async ({ yak, page }) => {
        await yak.open(saved);
        yak.answer('POST', path, () => undefined);

        await page.getByRole('button', { name: 'Move MIRROR_KEY into Yak' }).click();
        await expect(page.getByTestId('dataset-login-value')).toHaveCount(0);
        await page.getByTestId('dataset-login-save').click();

        expect((await yak.waitForSent('POST', path)).body).toEqual({ name: 'MIRROR_KEY', secret: '' });
    });

    test('says before a removal that the value on the server counts again', async ({ yak, page }) => {
        await yak.open(saved, (props) => { props.logins.find((login: { name: string }) => login.name === 'STORE_USERNAME').isOnServer = true; });
        yak.answer('DELETE', `${path}/1`, () => { yak.props.logins = []; });

        await page.getByTestId('dataset-login-remove-STORE_USERNAME').click();
        await expect(page.getByText('Yak uses that one again')).toBeVisible();
        await page.getByTestId('dataset-login-remove-confirm').click();

        await expect(page.getByText('No logins yet')).toBeVisible();
    });
});
