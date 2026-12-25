import { expect, test } from '../support/yak.ts';

test('an idea hides the repository, starts for the person alone and gives the picks back', async ({ yak, page }) => {
    await yak.open('new-thread/ready');
    await expect(page.getByTestId('start-visibility-team')).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByText('acme/app')).toBeVisible();

    await page.getByTestId('start-mode-idea').click();
    await expect(page.getByText('acme/app')).toHaveCount(0);
    await expect(page.getByTestId('start-idea-note')).toContainText('No repository needed.');
    await expect(page.getByTestId('start-visibility-private')).toHaveAttribute('aria-pressed', 'true');

    await page.getByTestId('start-mode-fix').click();
    await expect(page.getByText('acme/app')).toBeVisible();
    await expect(page.getByTestId('start-visibility-team')).toHaveAttribute('aria-pressed', 'true');

    await page.getByTestId('start-mode-idea').click();
    await page.getByTestId('start-thread-description').fill('What if @acme/site could');
    await page.getByRole('button', { name: 'Start idea' }).click();
    expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ mode: 'idea', repo: 'workspace', repositories: [], visibility: 'private' });
});

test('the draft keeps the mode', async ({ yak, page }) => {
    await yak.open('new-thread/ready');
    await page.getByTestId('start-mode-idea').click();
    await page.getByTestId('start-thread-description').fill('What if');
    await page.reload();

    await expect(page.getByTestId('start-mode-idea')).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByTestId('start-thread-description')).toHaveValue('What if');
});
