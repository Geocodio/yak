import { expect, test } from '../support/yak.ts';

const fixture = 'new-thread/public-repos';
const strip = (page: import('playwright/test').Page) => page.getByTestId('public-repo-strip');

test('shows no strip and no badge for private repos', async ({ yak, page }) => {
    await yak.open('new-thread/ready');

    await expect(strip(page)).toHaveCount(0);
    await expect(page.getByTestId('public-repo-badge')).toHaveCount(0);
});

test('a public repo alone shows the badge and the public only strip', async ({ yak, page }) => {
    await yak.open(fixture, (props) => {
        props.defaultRepo = 'acme/cli';
    });

    await expect(page.getByTestId('start-thread-repo')).toContainText('Public repo');
    await expect(strip(page)).toHaveText('Public repo. Yak can only use acme/cli in this thread. Private repos and connections are off. The pull request is public.');
});

test('a public repo next to a private one shows the mixed strip and the fixed Context label', async ({ yak, page }) => {
    await yak.open(fixture);
    yak.answer('GET', '/threads/new/repository-access', () => ({ json: { allowed: true, reason: null } }));

    await page.getByTestId('add-repo').click();
    await page.getByRole('menuitem', { name: 'acme/cli' }).click();

    await expect(strip(page)).toHaveText('Public repo. The acme/cli part runs in its own sub-thread with limited access. The rest of this thread works as usual.');
    const chip = page.getByTestId('repo-chip').filter({ hasText: 'acme/cli' });
    await expect(chip.getByTestId('public-repo-badge')).toBeVisible();
    await expect(chip).toContainText('Context');
    await expect(chip.getByTestId('repo-role')).toHaveCount(0);
});

test('two public repos block Start and say why', async ({ yak, page }) => {
    await yak.open(fixture, (props) => {
        props.defaultRepo = 'acme/cli';
    });
    yak.answer('GET', '/threads/new/repository-access', () => ({ json: { allowed: true, reason: null } }));

    await page.getByTestId('start-thread-description').fill('Retry failed uploads');
    await expect(page.getByTestId('start-thread-submit')).toBeEnabled();
    await page.getByTestId('add-repo').click();
    await page.getByRole('menuitem', { name: 'acme/sdk' }).click();

    await expect(page.getByTestId('public-repos-refusal')).toHaveText('Start one thread for each public repo.');
    await expect(strip(page)).toHaveCount(0);
    await expect(page.getByTestId('start-thread-submit')).toBeDisabled();
});

test('a repo whose visibility is not known yet gets no badge, and still counts as public', async ({ yak, page }) => {
    await yak.open(fixture, (props) => {
        props.defaultRepo = 'acme/sdk';
    });

    await expect(page.getByTestId('public-repo-badge')).toHaveCount(0);
    await expect(strip(page)).toContainText('Yak can only use acme/sdk in this thread');
});

test('the @ menu marks public repos with the badge', async ({ yak, page }) => {
    await yak.open(fixture);

    await page.getByTestId('start-thread-description').fill('Fix @cl');

    await expect(page.getByTestId('at-repo-option').filter({ hasText: 'acme/cli' }).getByTestId('public-repo-badge')).toBeVisible();
});

test('the badge in a row keeps its name for a screen reader when only the globe shows', async ({ yak, page }) => {
    await yak.open(fixture);

    await page.getByTestId('start-thread-repo').click();

    await expect(page.getByRole('menuitemcheckbox', { name: /acme\/cli/ }).getByRole('img', { name: 'Public repo' })).toBeVisible();
});
