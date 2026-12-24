import { expect, test } from '../support/yak.ts';

const approval = '/threads/thread01/secret-requests/*/approval';

test('approves the item Yak found, for the websites and people on the card', async ({ page, yak }) => {
    await yak.open('thread/cards/secrets');
    const card = page.getByTestId('card-secret-request').filter({ hasText: 'Postmark test key' });
    await expect(card).toContainText('Yak needs it to send one test email and check the bounce webhook.');
    await expect(card.getByTestId('secret-item')).toContainText('Postmark, test server');
    await expect(card).toContainText('Claude does not see the key');

    await card.getByTestId('secret-hosts').fill('api.postmarkapp.com, postmarkapp.com');
    await card.getByTestId('secret-audience').click();
    await page.getByRole('option', { name: 'Everyone who writes here' }).click();
    await card.getByTestId('secret-approve').click();

    const sent = await yak.waitForSent('POST', /\/secret-requests\/\d+\/approval$/);
    expect(sent.body).toMatchObject({ source: '1password', item_id: 'item1', field_id: 'credential', hosts: ['api.postmarkapp.com', 'postmarkapp.com'], audience: 'thread', value: null });
});

test('warns about a key that Claude can see, and takes a pasted one', async ({ page, yak }) => {
    await yak.open('thread/cards/secrets', (props) => { props.secretRequests[1]!.isPublicRepo = true; });
    const card = page.getByTestId('card-secret-request').filter({ hasText: 'reports database' });
    await expect(card.getByTestId('secret-visible-warning')).toContainText('Claude can see this key, and this repository is public.');
    await expect(card.getByTestId('secret-hosts')).toHaveCount(0);

    await card.getByTestId('secret-switch').click();
    await expect(card.getByTestId('secret-approve')).toBeDisabled();
    await card.getByTestId('secret-value').fill('p4ssword-1');
    await card.getByTestId('secret-approve').click();

    expect((await yak.waitForSent('POST', /\/secret-requests\/\d+\/approval$/)).body).toMatchObject({ source: 'paste', value: 'p4ssword-1', item_id: null });
    await expect(card.getByTestId('secret-value')).toHaveValue('');
});

test('shows a person who cannot answer only whom the thread waits for', async ({ page, yak }) => {
    await yak.open('thread/cards/secrets');
    const card = page.getByTestId('card-secret-request').filter({ hasText: 'Stripe test key' });
    await expect(card).toContainText('Yak waits for Priya Shah to share a key');
    await expect(card.getByRole('button')).toHaveCount(0);
});

test('shows the vault while it loads, when it fails, when it is empty and when nothing fits', async ({ page, yak }) => {
    await yak.open('thread/cards/secrets', (props) => {
        const [first] = props.secretRequests;
        const vault = { ...first!.vault!, item: null, fields: [] };
        props.secretRequests = [
            { ...first!, id: 11, label: 'One', vault: { ...vault, state: 'loading', items: [] } },
            { ...first!, id: 12, label: 'Two', vault: { ...vault, state: 'failed', items: [], error: '1Password did not answer. Try again in a moment.' } },
            { ...first!, id: 13, label: 'Three', vault: { ...vault, items: [] } },
            { ...first!, id: 14, label: 'Four', vault },
            { ...first!, id: 15, label: 'Five', vault: null, hasBrokenVault: true },
        ];
    });
    const card = (label: string) => page.getByTestId('card-secret-request').filter({ hasText: `key: ${label}` });
    await expect(card('One').getByTestId('secret-vault-loading')).toBeVisible();
    await expect(card('One').getByTestId('secret-decline')).toBeEnabled();
    await expect(card('Two').getByTestId('secret-vault-error')).toContainText('did not answer');
    await expect(card('Three').getByTestId('secret-vault-empty')).toContainText('is empty');
    await expect(card('Four')).toContainText('Nothing looks like this key');
    await expect(card('Four').getByTestId('secret-approve')).toBeDisabled();
    await expect(card('Five')).toContainText('1Password refused Yak’s token');
    await expect(card('Five').getByTestId('secret-value')).toBeVisible();

    await card('Two').getByTestId('secret-look-again').click();
    expect((await yak.waitForSent('POST', '/threads/thread01/secret-requests/12/item')).body).toMatchObject({ item_id: null });
});

test('shows the key on its way, and why it did not arrive', async ({ page, yak }) => {
    const run = { id: 1, kind: 'thread.secret:1', message: null, result: null, startedAt: '2026-01-01T00:00:00Z', finishedAt: null };
    await yak.open('thread/cards/secrets', (props) => {
        props.secretRequests[0]!.run = { ...run, status: 'pending' };
        props.secretRequests[1]!.run = { ...run, status: 'failed', message: 'The item is not in your vault any more, or the field is empty.' };
    });
    const [pending, failed] = [page.getByTestId('card-secret-request').nth(0), page.getByTestId('card-secret-request').nth(1)];
    await expect(pending.getByTestId('pending-action')).toBeVisible();
    await expect(pending.getByTestId('secret-decline')).toHaveText('Cancel');
    await expect(failed.getByTestId('secret-failure')).toContainText('not in your vault any more');
    await expect(failed.getByTestId('secret-approve')).toBeEnabled();

    await failed.getByTestId('secret-decline').click();
    await yak.waitForSent('DELETE', /\/secret-requests\/\d+$/);
});

test('says what is wrong with a pasted key', async ({ page, yak }) => {
    await yak.open('thread/cards/secrets', (props) => { props.secretRequests = [{ ...props.secretRequests[0]!, vault: null }]; });
    yak.answer('POST', approval, () => { yak.props.errors = { value: 'Yak can only hide a key of at least 8 characters.' }; });
    await page.getByTestId('secret-value').fill('abc');
    await page.getByTestId('secret-approve').click();
    await expect(page.getByText('at least 8 characters')).toBeVisible();
    await expect(page.getByTestId('secret-value')).toHaveValue('abc');
});

test('lists the keys of the thread and takes one back', async ({ page, yak }) => {
    await yak.open('thread/cards/secrets', undefined, '/threads/thread01?panel=environment');
    const rows = page.getByTestId('shared-secret');
    await expect(rows.nth(0)).toContainText('Only to api.sendgrid.com, for messages of Jane Cooper');
    await expect(rows.nth(1)).toContainText('Claude can see it');
    await page.getByRole('button', { name: 'Remove the key: Sendgrid test key' }).click();
    await yak.waitForSent('DELETE', /\/threads\/thread01\/secrets\/\d+$/);
});
