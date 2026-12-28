import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

const searchPath = '/threads/thread01/linear-issues/search';

/** Opens the search for the first ticket from the menu of the thread. */
async function openSearch(page: Page): Promise<void> {
    await page.getByTestId('thread-menu').click();
    await page.getByTestId('thread-menu-linear').click();
}

test.beforeEach(async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
});

test('links the first ticket from the menu, and the header has no button before there is one', async ({ yak, page }) => {
    await yak.open('thread/families/linear-tickets', (props) => {
        props.familyLinearIssues.issues = [];
    });
    yak.answer('GET', searchPath, ({ query }) => ({ json: { state: 'ready', data: query.q === 'invite' ? [{ identifier: 'ENG-101', title: 'Invite teammates by email', url: 'https://linear.app/acme/issue/ENG-101', stateName: 'Todo', stateType: 'unstarted' }] : [], updatedAt: null, error: null } }));
    await expect(page.getByTestId('thread-title')).toBeVisible();
    await expect(page.getByTestId('thread-header-linear-tickets')).toHaveCount(0);

    await openSearch(page);
    await expect(page.getByLabel('Search Linear tickets')).toBeFocused();
    await page.getByLabel('Search Linear tickets').fill('invite');
    await expect(page.getByTestId('linear-result-ENG-101')).toContainText('Invite teammates by email');
    expect((await yak.waitForSent('GET', searchPath)).query.q).toBe('invite');

    await page.getByTestId('linear-result-ENG-101').click();
    expect((await yak.waitForSent('POST', '/threads/thread01/linear-issues')).body).toEqual({ issue: 'ENG-101' });
});

test('says so when Linear cannot be reached', async ({ yak, page }) => {
    await yak.open('thread/families/linear-tickets', (props) => {
        props.familyLinearIssues.issues = [];
    });
    yak.answer('GET', searchPath, { json: { state: 'unreachable', data: null, updatedAt: null, error: 'Linear could not be reached.' } });

    await openSearch(page);
    await page.getByLabel('Search Linear tickets').fill('invite');
    await expect(page.getByTestId('linear-search-unreachable')).toContainText('Could not reach Linear');
});

test('Try again asks Linear at once, and the searches after it do not', async ({ yak, page }) => {
    await yak.open('thread/families/linear-tickets', (props) => {
        props.familyLinearIssues.issues = [];
    });
    yak.answer('GET', searchPath, { json: { state: 'unreachable', data: null, updatedAt: null, error: null } });
    const search = page.getByLabel('Search Linear tickets');

    await openSearch(page);
    await search.fill('invite');
    await page.getByRole('button', { name: 'Try again' }).click();
    expect((await yak.waitForSent('GET', searchPath, 2)).query).toEqual({ q: 'invite', retry: '1' });

    await search.fill('login');
    expect((await yak.waitForSent('GET', searchPath, 3)).query).toEqual({ q: 'login' });
    await search.fill('invite');
    expect((await yak.waitForSent('GET', searchPath, 4)).query).toEqual({ q: 'invite' });
});

test('shows "2 tickets" with two dots and lists them', async ({ yak, page }) => {
    await yak.open('thread/families/linear-tickets');

    const button = page.getByTestId('thread-header-linear-tickets');
    await expect(button).toContainText('2 tickets');
    await expect(button.locator('span[aria-hidden] > span')).toHaveCount(2);
    await button.click();
    await expect(page.getByTestId('linear-ticket-ENG-101')).toContainText('Invite teammates by email');
    await expect(page.getByTestId('linear-ticket-ENG-101')).toContainText('In Progress · Jane Cooper');
    await expect(page.getByTestId('linear-ticket-ENG-102')).toContainText('Done');
    await expect(page.getByTestId('linear-ticket-ENG-101')).toHaveAttribute('href', /linear\.app|example/);

    await page.getByTestId('linear-unlink-ENG-101').click();
    await page.getByRole('menuitem', { name: 'Unlink' }).click();
    const row = yak.props.familyLinearIssues.issues[0].rowId;
    await yak.waitForSent('DELETE', `/threads/thread01/linear-issues/${row}`);
});

test('clicking Create Linear ticket posts to the create route', async ({ yak, page }) => {
    await yak.open('thread/families/linear-tickets', (props) => {
        props.familyLinearIssues.issues = [];
    });

    await openSearch(page);
    await page.getByTestId('linear-create').click();
    await yak.waitForSent('POST', '/threads/thread01/linear-issues/create');
});

test('shows a link in progress for each ticket, and a failed one by name', async ({ yak, page }) => {
    const run = (id: number, reference: string, status: 'pending' | 'failed') => ({ id, kind: `linear-issue.link:${reference}`, status, message: status === 'failed' ? 'Linear has no ticket for that reference.' : null, result: null, startedAt: new Date().toISOString(), finishedAt: null });
    await yak.open('thread/families/linear-tickets', (props) => {
        props.actionRuns = { 'linear-issue.link:ENG-201': run(7, 'ENG-201', 'pending'), 'linear-issue.link:ENG-202': run(8, 'ENG-202', 'pending'), 'linear-issue.link:ENG-203': run(9, 'ENG-203', 'failed') };
    });
    await page.getByTestId('thread-header-linear-tickets').click();
    const popup = page.getByTestId('linear-tickets-popup');
    await expect(popup.getByTestId('pending-action')).toHaveCount(2);
    await expect(popup).toContainText('Linking ENG-201');
    await expect(popup).toContainText('Linking ENG-202');
    await expect(popup).toContainText('Could not link ENG-203');
});

test('the header names a first ticket while it is linked, and says when that failed', async ({ yak, page }) => {
    const openWith = (run: { status: 'pending' | 'failed'; message: string | null }) => yak.open('thread/families/linear-tickets', (props) => {
        props.familyLinearIssues.issues = [];
        props.actionRuns = { 'linear-issue.link:ENG-201': { id: 7, kind: 'linear-issue.link:ENG-201', result: null, startedAt: new Date().toISOString(), finishedAt: null, ...run } };
    });
    const button = page.getByTestId('thread-header-linear-tickets');

    await openWith({ status: 'pending', message: null });
    await expect(button).toHaveText('Linking ENG-201');

    await openWith({ status: 'failed', message: 'Linear has no ticket for that reference.' });
    await expect(button).toHaveText('Could not link ENG-201');
    await button.click();
    await expect(page.getByTestId('linear-tickets-popup')).toContainText('Linear has no ticket for that reference.');
    await expect(page.getByLabel('Search Linear tickets')).toBeVisible();
});

test('the check card says a ticket could not be read when Linear gave no state', async ({ yak, page }) => {
    await yak.open('thread/families/linear-check', (props) => {
        props.linearIssueCheck!.stateName = null;
    });
    const card = page.getByTestId('linear-check-card');
    await expect(card).toHaveText(/ENG-102 could not be read from Linear/);
    await expect(card.getByRole('button', { name: 'Move to In Progress' })).toBeVisible();
    await expect(card.getByRole('button', { name: 'Leave it as it is' })).toBeVisible();
});

test('the check card answers', async ({ yak, page }) => {
    await yak.open('thread/families/linear-check');

    const card = page.getByTestId('linear-check-card');
    await expect(card).toContainText('ENG-102 is Done in Linear');
    await card.getByRole('button', { name: 'Move to In Progress' }).click();
    const sent = await yak.waitForSent('POST', /\/threads\/thread01\/linear-issues\/\d+\/answer$/);
    expect(sent.body).toEqual({ move: true });

    await card.getByRole('button', { name: 'Leave it as it is' }).click();
    expect((await yak.waitForSent('POST', /\/answer$/, 2)).body).toEqual({ move: false });
});

test('the phone shows the button full width', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await yak.open('thread/families/linear-tickets');
    await expect(page.getByTestId('thread-header-linear-tickets-phone')).toContainText('2 tickets');
});

test('a phone links the first ticket from the menu of the thread', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await yak.open('thread/families/linear-tickets', (props) => {
        props.familyLinearIssues.issues = [];
    });
    await expect(page.locator('[data-testid^="thread-header-linear-tickets"]')).toHaveCount(0);

    await openSearch(page);
    const sheet = page.getByTestId('linear-tickets-sheet');
    await expect(sheet.getByTestId('linear-search-input')).toBeFocused();
    await sheet.getByTestId('linear-create').click();

    await yak.waitForSent('POST', '/threads/thread01/linear-issues/create');
    await expect(sheet).toHaveCount(0);
});

test('the check card shows on the phone', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await yak.open('thread/families/linear-check');
    await expect(page.getByTestId('linear-check-card')).toContainText('ENG-102 is Done in Linear');
    await page.getByRole('button', { name: 'Leave it as it is' }).click();
    expect((await yak.waitForSent('POST', /\/answer$/)).body).toEqual({ move: false });
});
