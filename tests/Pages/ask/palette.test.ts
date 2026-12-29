import { expect, test } from '../support/yak.ts';

test('words that find something still pick the match, also when Enter is faster than the search', async ({ yak, page }) => {
    await yak.open('ask/home');
    let release = (): void => undefined;
    const held = new Promise<void>((resolve) => { release = resolve; });
    yak.answer('GET', '/palette/search', async () => {
        await held;

        return { json: { threads: [{ id: 'expnrt01', title: 'zebra export', repo: 'acme/app', status: 'open' }], repositories: [], pullRequests: [] } };
    });
    yak.serve('ask/thread');
    await page.keyboard.press('Control+k');
    await page.getByTestId('app-palette').fill('zebra');
    await page.getByTestId('app-palette').press('Enter');
    release();
    await expect(page).toHaveURL(/\/threads\/expnrt01/);
    expect(yak.sentTo('POST', '/ask/messages')).toEqual([]);
});

test('Enter still asks Yak when only the docs match', async ({ yak, page }) => {
    await yak.open('ask/home');
    yak.answer('GET', '/palette/search', () => ({ json: { threads: [], repositories: [], pullRequests: [], docs: [{ title: 'Troubleshooting', heading: 'Usage limit', url: 'https://docs.example.com/troubleshooting/#usage-limit', snippet: [] }] } }));
    yak.answer('POST', '/ask/messages', () => ({ status: 500, json: {} }));
    await page.keyboard.press('Control+k');
    await page.getByTestId('app-palette').fill('zebra limit');
    await expect(page.getByTestId(/^palette-action-doc:/)).toContainText('Troubleshooting › Usage limit');
    await expect(page.getByTestId('palette-ask')).toHaveAttribute('data-selected', 'true');
    await page.getByTestId('app-palette').press('Enter');
    await yak.waitForSent('POST', '/ask/messages');
});

test('Cmd+J in the open palette closes it and opens the conversation, ready to type', async ({ yak, page }) => {
    await yak.open('ask/home');
    await page.keyboard.press('Control+k');
    await page.getByTestId('app-palette').press('Control+j');
    await expect(page.getByTestId('app-palette')).toHaveCount(0);
    await expect(page.getByTestId('ask-field')).toBeFocused();
    await page.keyboard.type('Ready');
    await expect(page.getByTestId('ask-field')).toHaveValue('Ready');
    // Also over the conversation itself, which stays open.
    await page.keyboard.press('Control+k');
    await page.getByTestId('app-palette').press('Control+j');
    await expect(page.getByTestId('app-palette')).toHaveCount(0);
    await expect(page.locator('.ask-page')).toHaveAttribute('inert', '');
});

test('an earlier question shows up and opens the conversation at its answer', async ({ yak, page }) => {
    await yak.open('ask/home');
    await page.keyboard.press('Control+k');
    await page.getByTestId('app-palette').fill('how long are logs kept');
    await page.getByRole('button', { name: /How long do we keep the logs/ }).click();
    await expect(page.locator('.is-found')).toContainText('30 days.');
    await expect(page.locator('.is-found')).toBeInViewport();
});

test('the settings pick the account of the conversation', async ({ yak, page }) => {
    await yak.open('ask/claude-accounts');
    await page.getByTestId('conversation-account-picker').click();
    await page.getByTestId(/^conversation-account-\d+$/).filter({ hasText: 'Jane' }).click();
    expect((await yak.waitForSent('PUT', '/settings/claude-accounts/conversation')).body).toEqual({ account_id: expect.any(Number) });
});

test('usage shows the questions as their own kind of work', async ({ yak, page }) => {
    await yak.open('ask/usage');
    const row = page.getByTestId('usage-breakdown').getByRole('button', { name: 'Ask Yak' });
    await expect(row).toBeVisible();
    await row.click();
    await expect(page.getByText('Your questions of March 2')).toBeVisible();
});
