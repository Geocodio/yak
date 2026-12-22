import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';

const start = 'families/start';

/** Yak can reach every repository except the one that is named. */
function allowAccessExcept(yak: Yak, blocked: string[] = []): void {
    yak.answer('GET', '/threads/new/repository-access', (sent) => ({ json: blocked.includes(sent.query.repo) ? { allowed: false, reason: `Yak cannot reach ${sent.query.repo}.` } : { allowed: true, reason: null } }));
}

async function addRepository(page: Page, slug: string): Promise<void> {
    await page.getByTestId('add-repo').click();
    await page.getByRole('option', { name: slug }).click();
}

test('adds a context repository, shows the note and the count, and the progress after starting', async ({ yak, page }) => {
    allowAccessExcept(yak);
    await yak.open(start);
    await page.getByTestId('start-thread-description').fill('Move invoices to cursor pagination');
    await addRepository(page, 'acme/docs');

    await expect(page.getByTestId('repo-chip')).toHaveCount(2);
    await expect(page.getByTestId('expected-pr-count')).toContainText('2 pull requests expected');
    await page.getByTestId('repo-role').click();
    await page.getByText('Context, Yak only reads it').click();
    await expect(page.getByTestId('expected-pr-count')).toContainText('1 pull request expected');
    await expect(page.getByTestId('repo-note')).toContainText('Yak only reads acme/docs.');

    yak.answer('POST', '/threads', () => {
        yak.props.flash.startedThreadId = 'thread99';
    });
    yak.answer('GET', '/threads/thread99/repositories', {
        json: { isReady: false, repositories: [{ repo: 'acme/api', role: 'primary', status: 'cloning' }, { repo: 'acme/docs', role: 'context', status: 'queued' }] },
    });
    await page.getByTestId('start-thread-submit').click();

    const sent = await yak.waitForSent('POST', '/threads');
    expect(sent.body.repositories).toEqual([{ repo: 'acme/docs', role: 'context' }]);
    await expect(page.getByTestId('repo-progress')).toBeVisible();
    await expect(page.getByTestId('repo-progress-row')).toHaveCount(2);
    await expect(page.getByTestId('repo-progress')).toContainText('acme/docs');
    await expect(page.getByTestId('repo-progress')).not.toContainText('Running setup');
});

test('shows avatar chips, a Repositories label and a primary menu that switches the primary repository', async ({ yak, page }) => {
    await yak.open(start);

    await expect(page.getByText('Repositories', { exact: true })).toBeVisible();
    await expect(page.getByTestId('repo-avatar').first()).toHaveText('A');
    await page.getByTestId('start-thread-repo').click();
    await page.getByRole('option', { name: 'beta/docs' }).click();
    await expect(page.getByTestId('repo-chip')).toContainText('beta/docs');
    await expect(page.getByTestId('repo-avatar').first()).toHaveText('B');
    await expect(page.getByRole('button', { name: 'Add repo' })).toBeVisible();
});

test('labels the submit button by mode and shows the counter and the note link', async ({ yak, page }) => {
    allowAccessExcept(yak);
    await yak.open(start);

    await expect(page.getByTestId('start-thread-submit')).toContainText('Start change');
    await addRepository(page, 'acme/docs');
    await expect(page.getByTestId('expected-pr-count')).toContainText('2 pull requests expected');
    await expect(page.getByTestId('repo-note')).toContainText('How multi-repo threads work');
    await page.getByTestId('start-mode-research').click();
    await expect(page.getByTestId('start-thread-submit')).toContainText('Start research');
    await expect(page.getByTestId('expected-pr-count')).toHaveCount(0);
});

test('disables Add repo and shows the counter at six repositories', async ({ yak, page }) => {
    allowAccessExcept(yak);
    await yak.open(start);

    for (const name of ['docs', 'web', 'cli', 'sdk', 'ops']) {
        await addRepository(page, `acme/${name}`);
    }

    await expect(page.getByTestId('repo-chip')).toHaveCount(6);
    await expect(page.getByTestId('repo-limit')).toContainText('6 of 6 repos');
    await expect(page.getByTestId('repo-limit')).toContainText('A thread can use up to 6 repos.');
    await expect(page.getByRole('button', { name: 'Add repo' })).toBeDisabled();
});

test('shows an unreachable chip and callout, blocks the submit, and Remove it clears the block', async ({ yak, page }) => {
    allowAccessExcept(yak, ['acme/secret']);
    await yak.open(start);
    await page.getByTestId('start-thread-description').fill('Move invoices to cursor pagination');
    await addRepository(page, 'acme/secret');

    await expect(page.locator('[data-unreachable="true"]')).toBeVisible();
    await expect(page.getByTestId('repo-error')).toContainText('Yak cannot reach acme/secret.');
    await expect(page.getByTestId('repo-error')).toContainText('How Yak gets access');
    await expect(page.getByTestId('start-thread-blocked')).toContainText('Remove acme/secret or fix its access to start.');
    await expect(page.getByTestId('start-thread-submit')).toBeDisabled();
    await page.getByTestId('repo-remove-blocked').click();
    await expect(page.getByTestId('start-thread-blocked')).toHaveCount(0);
    await expect(page.getByTestId('repo-chip')).toHaveCount(1);
    await expect(page.getByTestId('start-thread-submit')).toBeEnabled();
});

test('removes an added repository from its chip and keeps the others', async ({ yak, page }) => {
    allowAccessExcept(yak);
    await yak.open(start);
    await page.getByTestId('start-thread-description').fill('Move invoices to cursor pagination');
    await addRepository(page, 'acme/docs');
    await addRepository(page, 'acme/web');
    await expect(page.getByTestId('repo-chip')).toHaveCount(3);

    await page.getByRole('button', { name: 'Remove acme/docs' }).click();
    await expect(page.getByTestId('repo-chip')).toHaveCount(2);
    await expect(page.getByTestId('expected-pr-count')).toContainText('2 pull requests expected');

    await page.getByTestId('start-thread-submit').click();
    expect((await yak.waitForSent('POST', '/threads')).body.repositories).toEqual([{ repo: 'acme/web', role: 'changes' }]);
});

test('starts a thread without a repository from the first choice of the picker', async ({ yak, page }) => {
    await yak.open(start);
    await page.getByTestId('start-thread-description').fill('Write a short report on last quarter');
    await page.getByTestId('start-thread-repo').click();
    await page.getByText('None, added when needed').click();

    await expect(page.getByTestId('start-thread-repo')).toContainText('None');
    await expect(page.getByTestId('start-thread-repo')).toContainText('Added when needed');
    await page.getByTestId('start-thread-submit').click();
    expect((await yak.waitForSent('POST', '/threads')).body.repo).toBe('workspace');
});
