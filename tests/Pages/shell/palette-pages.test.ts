import { expect, test } from '../support/yak.ts';
import { openPalette } from './helpers.ts';

const palette = (page: import('playwright/test').Page) => page.getByTestId('app-palette');
const action = (page: import('playwright/test').Page, id: string) => page.getByTestId(`palette-action-${id}`);

test('Repositories lists Add repository and it goes to the form', async ({ yak, page }) => {
    await yak.open('shell/repositories');
    await openPalette(page);

    await expect(action(page, 'repositories-add')).toContainText('Add repository');
    // The conversation is the first row, the action of the page is the next one.
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');

    await expect.poll(() => yak.sentTo('GET', '/repos/create').length).toBe(1);
});

test('a repository page lists its own actions', async ({ yak, page }) => {
    await yak.open('shell/repository');
    await openPalette(page);

    await expect(action(page, 'this-repository-set-approval-level')).toContainText('Set approval level');
    await expect(action(page, 'this-repository-go-previews')).toContainText('Go to Previews');
    await expect(action(page, 'this-repository-new-thread')).toContainText('New thread in this repository');
    await expect(action(page, 'this-repository-open-github')).toContainText('Open on GitHub');
    await expect(action(page, 'this-repository-concerns')).toContainText('Open the concerns');
});

test('a PR review page lists Open the pull request on GitHub', async ({ yak, page }) => {
    await yak.open('shell/pr-review');
    await openPalette(page);

    await expect(action(page, 'review-open-pull-request')).toContainText('Open the pull request on GitHub');
});

test('a deployment page lists the preview actions, and destroy asks before it acts', async ({ yak, page }) => {
    await yak.open('shell/deployment');
    await openPalette(page);

    await expect(page.getByRole('dialog')).toContainText('This deployment');
    await expect(action(page, 'deployment-open-preview')).toContainText('Open the preview');
    await expect(action(page, 'deployment-destroy')).toContainText('Destroy the preview');

    await palette(page).fill('destroy');
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('palette-confirm')).toBeVisible();
    await page.getByTestId('palette-confirm-cancel').click();
    await expect(page.getByTestId('palette-confirm')).toHaveCount(0);
    expect(yak.sent.filter((sent) => sent.method === 'DELETE')).toEqual([]);

    await page.keyboard.press('Enter');
    await expect(page.getByText('Destroy this deployment')).toBeVisible();
    await page.getByTestId('palette-confirm-accept').click();

    await expect(palette(page)).toHaveCount(0);
    await expect.poll(() => yak.sent.filter((sent) => sent.method === 'DELETE').length).toBe(1);
});

test('SSH keys lists Add SSH key and it opens the add form', async ({ yak, page }) => {
    await yak.open('shell/ssh-keys');
    await openPalette(page);

    await expect(action(page, 'ssh-add-key')).toContainText('Add SSH key');
    await palette(page).fill('add ssh');
    await page.keyboard.press('Enter');

    await expect(page.getByTestId('ssh-key-public')).toBeVisible();
});

test('Claude accounts lists Add Claude account and it opens the add dialog', async ({ yak, page }) => {
    // The accounts arrive in a second request; the actions are offered once they have.
    await yak.open('shell/claude-accounts', (props) => {
        props.accounts = [];
        props.yakAccounts = [];
    });
    await openPalette(page);

    await palette(page).fill('add claude');
    await expect(action(page, 'claude-accounts-add')).toBeVisible();
    await page.keyboard.press('Enter');

    await expect(page.getByTestId('account-save')).toBeVisible();
});
