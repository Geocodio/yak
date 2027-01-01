import type { Page } from 'playwright/test';
import type { ActionRun } from '@/types/async';
import type { ExistingWorkThread, OpenPullRequest, OpenWorkList } from '@/types/existing-work';
import { expect, test, type Yak } from '../support/yak.ts';

const description = (page: Page) => page.getByTestId('start-thread-description');
const rows = (page: Page) => page.getByTestId('work-row');

const thread: ExistingWorkThread = { id: 'thread01', isVisible: true, title: 'Fix the CSV import dates', lastActiveAt: null, owner: { name: 'Jane Cooper', firstName: 'Jane' }, request: 'none' };
const privateThread: ExistingWorkThread = { ...thread, id: 'hidden01', isVisible: false, title: null, owner: { name: 'Dana Reed', firstName: 'Dana' } };
const pullRequest = (change: Partial<OpenPullRequest>): OpenPullRequest => ({
    repo: 'acme/app', number: 482, title: 'Add saved views to the orders table', url: `https://github.com/acme/app/pull/${change.number ?? 482}`, branch: 'feat/saved-views', isDraft: true, isMine: true, isFork: false, author: 'jane', failedChecks: 0, thread: null, ...change,
});
const list: OpenWorkList = {
    defaultBranch: 'main',
    hasMore: false,
    pullRequests: [
        pullRequest({}),
        pullRequest({ number: 479, title: 'Fix date parsing in the CSV import', branch: 'fix/csv-dates', isDraft: false, thread }),
        pullRequest({ number: 475, title: 'Move billing emails to the new layout', branch: 'feat/billing-emails', isDraft: false, isMine: false, author: 'dana', thread: privateThread }),
        pullRequest({ number: 471, title: 'Update the translations', branch: 'patch-1', isDraft: false, isMine: false, isFork: true, author: 'visitor' }),
    ],
    branches: [{ name: 'spike/search-index', thread: null }],
};

async function openForm(yak: Yak, page: Page): Promise<void> {
    await yak.open('new-thread/ready');
    yak.answer('GET', '/threads/new/existing-work', { json: list });
    yak.answer('POST', '/threads', () => {});
    await expect(page.getByTestId('work-chip')).toHaveText('New branch');
}

async function pick(page: Page, title: string): Promise<void> {
    await page.getByTestId('work-chip').click();
    await rows(page).filter({ hasText: title }).click();
    await expect(page.getByTestId('work-picker')).toHaveCount(0);
}

test.describe('picking the work', () => {
    test('a thread starts on the picked pull request', async ({ yak, page }) => {
        await openForm(yak, page);
        await page.getByTestId('work-chip').click();

        await expect(page.getByRole('group', { name: 'Your pull requests' }).getByTestId('work-row')).toHaveCount(2);
        await expect(page.getByRole('group', { name: 'Other pull requests' }).getByTestId('work-row')).toHaveCount(2);
        await expect(page.getByRole('group', { name: 'Branches without a pull request' }).getByTestId('work-row')).toHaveCount(1);
        await expect(rows(page).filter({ hasText: 'Update the translations' })).toBeDisabled();

        await rows(page).filter({ hasText: 'Add saved views' }).click();
        await expect(page.getByTestId('work-chip')).toHaveText('#482 Add saved views to the orders table');
        await expect(page.getByTestId('work-note')).toHaveText('Yak adds commits to feat/saved-views, fixes failed CI and answers reviews on #482. It never force-pushes.');
        await expect(description(page)).toHaveAttribute('placeholder', 'What should Yak do next? (optional)');

        await description(page).fill('Fix the failed checks');
        await page.getByRole('button', { name: 'Start on #482' }).click();

        const { body } = await yak.waitForSent('POST', '/threads');
        expect(body).toMatchObject({ repo: 'acme/app', pull_request: 482, description: 'Fix the failed checks' });
        expect(body).not.toHaveProperty('branch');
    });

    test('a change on a pull request starts without text, and nothing else does', async ({ yak, page }) => {
        await openForm(yak, page);
        const start = page.getByTestId('start-thread-submit');
        await expect(start).toBeDisabled();
        await pick(page, 'spike/search-index');
        await expect(start).toBeDisabled();
        await pick(page, 'Add saved views');
        await expect(start).toBeEnabled();
        await description(page).fill('ab');
        await expect(start).toBeDisabled();
        await description(page).fill('');
        await page.getByTestId('start-mode-research').click();
        await expect(start).toBeDisabled();
        await page.getByTestId('start-mode-fix').click();

        await page.getByRole('button', { name: 'Start on #482' }).click();
        expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ mode: 'fix', pull_request: 482, description: '' });
    });

    test('a thread starts on a branch without a pull request', async ({ yak, page }) => {
        await openForm(yak, page);
        await pick(page, 'spike/search-index');
        await expect(page.getByTestId('work-note')).toContainText('opens a pull request for it');

        await description(page).fill('Finish the index');
        await page.getByRole('button', { name: 'Start on this branch' }).click();

        const { body } = await yak.waitForSent('POST', '/threads');
        expect(body).toMatchObject({ branch: 'spike/search-index' });
        expect(body).not.toHaveProperty('pull_request');
    });

    test('goes back to a new branch', async ({ yak, page }) => {
        await openForm(yak, page);
        await pick(page, 'Add saved views');
        await page.getByRole('button', { name: 'Go back to a new branch' }).click();
        await expect(page.getByTestId('work-chip')).toHaveText('New branch');

        await description(page).fill('Fix the footer');
        await page.getByRole('button', { name: 'Start change' }).click();
        expect((await yak.waitForSent('POST', '/threads')).body).not.toHaveProperty('pull_request');
    });

    test('finds by text with the keyboard alone', async ({ yak, page }) => {
        await openForm(yak, page);
        await page.getByTestId('work-chip').press('Enter');
        await expect(page.getByTestId('work-search')).toBeFocused();
        await expect(rows(page)).toHaveCount(6);

        await page.keyboard.type('nothing like this');
        await expect(page.getByTestId('work-status')).toHaveText('No open pull request or branch matches.');

        await page.getByTestId('work-search').fill('csv');
        await expect(rows(page)).toHaveCount(1);
        await page.keyboard.press('ArrowDown');
        await expect(rows(page)).toBeFocused();
        await page.keyboard.press('ArrowUp');
        await page.keyboard.press('Enter');
        await expect(page.getByTestId('work-chip')).toContainText('#479');
    });

    test('asks GitHub when the repository has more than the list holds', async ({ yak, page }) => {
        await openForm(yak, page);
        yak.answer('GET', '/threads/new/existing-work', ({ query }) => ({ json: query.number === '12' ? { ...list, hasMore: true, pullRequests: [pullRequest({ number: 12, title: 'An old one' })] } : { ...list, hasMore: true } }));
        await page.getByTestId('work-chip').click();
        await expect(rows(page)).toHaveCount(6);
        await page.getByTestId('work-search').fill('#12');
        await expect(page.getByTestId('work-status')).toHaveText('Searching GitHub');
        await page.clock.runFor(400);

        await expect(rows(page)).toHaveText(/An old one/);
    });

    test('says that GitHub did not answer, and tries again', async ({ yak, page }) => {
        await openForm(yak, page);
        yak.answer('GET', '/threads/new/existing-work', { status: 503, json: { state: 'unreachable', data: null } });
        await page.getByTestId('work-chip').click();
        await expect(page.getByTestId('work-status')).toContainText('GitHub did not answer.');

        yak.answer('GET', '/threads/new/existing-work', { json: list });
        await page.getByRole('button', { name: 'Try again' }).click();
        await expect(rows(page)).toHaveCount(6);
    });
});

test.describe('a pasted link', () => {
    const paste = (page: Page, text: string) => description(page).pressSequentially('').then(() => page.keyboard.insertText(text));

    test('in the text box picks the pull request', async ({ yak, page }) => {
        await openForm(yak, page);
        await paste(page, 'Fix the checks of https://github.com/Acme/App/pull/482');

        await expect(page.getByTestId('work-chip')).toContainText('#482 Add saved views');
        expect((await yak.waitForSent('GET', '/threads/new/existing-work')).query).toEqual({ repo: 'acme/app', number: '482' });
    });

    test('to a closed pull request says why nothing is picked', async ({ yak, page }) => {
        await openForm(yak, page);
        await paste(page, 'https://github.com/acme/app/pull/7');

        await expect(page.getByTestId('work-link-problem')).toHaveText('Pull request #7 is not open in acme/app. Yak starts a new branch.');
        await expect(page.getByTestId('work-chip')).toHaveText('New branch');
        await expect(page.getByTestId('start-thread-submit')).toBeEnabled();
    });

    test('in the search field picks the pull request, or says why not', async ({ yak, page }) => {
        await openForm(yak, page);
        await page.getByTestId('work-chip').click();
        await page.getByTestId('work-search').fill('https://github.com/acme/app/pull/471');
        await expect(page.getByTestId('work-status')).toHaveText('#471 comes from a fork, and Yak cannot push to a fork.');

        await page.getByTestId('work-search').fill('https://github.com/acme/app/pull/482');
        await expect(page.getByTestId('work-picker')).toHaveCount(0);
        await expect(page.getByTestId('work-chip')).toContainText('#482');
    });
});

test.describe('work that has a thread', () => {
    test('opens the thread and takes the text along', async ({ yak, page }) => {
        await openForm(yak, page);
        await description(page).fill('Also accept two-digit years.');
        await pick(page, 'Fix date parsing');

        await expect(page.getByTestId('existing-thread')).toContainText('This pull request already has a thread');
        await expect(page.getByTestId('existing-thread')).toContainText('Your text comes along.');
        await expect(page.getByTestId('start-thread-submit')).toHaveCount(0);

        await page.getByTestId('existing-thread-open').click();
        expect((await yak.waitForSent('PUT', '/threads/thread01/draft')).body).toEqual({ body: 'Also accept two-digit years.', append: true });
        await yak.waitForSent('GET', '/threads/thread01');
    });

    test('stays on the page when the text is not saved', async ({ yak, page }) => {
        await openForm(yak, page);
        yak.answer('PUT', '/threads/thread01/draft', { status: 500, json: {} });
        await description(page).fill('Also accept two-digit years.');
        await pick(page, 'Fix date parsing');
        await page.getByTestId('existing-thread-open').click();

        await expect(page.getByTestId('existing-thread').getByRole('alert')).toHaveText('Your text could not be saved in that thread. Try again.');
        expect(yak.sentTo('GET', '/threads/thread01')).toHaveLength(0);
    });

    test('can still start another one', async ({ yak, page }) => {
        await openForm(yak, page);
        await description(page).fill('Try another way');
        await pick(page, 'Fix date parsing');
        await page.getByTestId('existing-thread-start-anyway').click();
        await page.getByRole('button', { name: 'Start on #479' }).click();

        expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ pull_request: 479 });
    });

    test('names the owner of a private thread and asks for access', async ({ yak, page }) => {
        await openForm(yak, page);
        yak.answer('POST', '/threads/hidden01/access-request', { json: { request: 'pending' } });
        await description(page).fill('Check dark mode');
        await pick(page, 'Move billing emails');

        await expect(page.getByTestId('existing-thread')).toContainText('Dana Reed has a private thread on this pull request');
        await expect(page.getByTestId('existing-thread-open')).toHaveCount(0);
        await page.getByTestId('existing-thread-request').click();

        await expect(page.getByTestId('existing-thread')).toContainText('Dana got your request.');
        await expect(page.getByTestId('existing-thread-request')).toHaveCount(0);
        await expect(description(page)).toHaveValue('Check dark mode');
    });
});

test.describe('your pull requests under the start screen', () => {
    const address = '/threads/new/my-pull-requests';
    const section = (page: Page) => page.getByTestId('my-pull-requests');
    const rowsOf = (page: Page) => section(page).getByRole('listitem');
    type Fetched = { state: 'loading' | 'ready' | 'refreshing' | 'unreachable'; data: OpenPullRequest[] | null; updatedAt: string | null; error: string | null };
    const fetched = (state: Fetched['state'], data: OpenPullRequest[] | null, updatedAt: string | null = '2026-12-15T09:00:00Z'): Fetched => ({ state, data, updatedAt: data === null ? null : updatedAt, error: state === 'unreachable' ? 'GitHub did not answer.' : null });
    const remember = (answer: Fetched) => (props: { myPullRequests: Fetched }): void => {
        props.myPullRequests = answer;
    };

    test('continues one in the text box and opens the thread of another', async ({ yak, page }) => {
        await yak.open('home/start', remember(fetched('ready', [pullRequest({ failedChecks: 2 }), list.pullRequests[1]])));

        await expect(section(page)).toContainText('acme/app #482, draft, 2 CI jobs failed');
        await expect(section(page).getByRole('link', { name: 'Open thread of #479' })).toHaveAttribute('href', '/threads/thread01');

        await section(page).getByRole('button', { name: 'Continue #482' }).click();
        await expect(page.getByTestId('work-chip')).toContainText('#482');
        await expect(description(page)).toBeFocused();
    });

    test('continues one as a change when the form was on Idea', async ({ yak, page }) => {
        await yak.open('home/start', remember(fetched('ready', [pullRequest({})])));
        yak.answer('POST', '/threads', () => {});
        await page.getByTestId('start-mode-idea').click();

        await section(page).getByRole('button', { name: 'Continue #482' }).click();
        await expect(page.getByTestId('start-mode-fix')).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByTestId('work-chip')).toContainText('#482');
        await description(page).fill('Finish this');
        await description(page).press('Control+Enter');
        expect((await yak.waitForSent('POST', '/threads')).body).toMatchObject({ mode: 'fix', repo: 'acme/app', pull_request: 482 });
    });

    test('shows placeholders while the job has read nothing yet', async ({ yak, page }) => {
        await yak.open('home/start', remember(fetched('loading', null)));
        await expect(page.getByRole('status', { name: 'Looking for your open pull requests' })).toBeVisible();
        await expect(rowsOf(page)).toHaveCount(0);
    });

    test('leaves when GitHub has none, and stays away when the last read had none', async ({ yak, page }) => {
        await yak.open('home/start', remember(fetched('ready', [])));
        await expect(page.getByTestId('start-examples')).toBeVisible();
        await expect(section(page)).toHaveCount(0);
    });

    test('shows the cached list with a quiet hint while it refreshes', async ({ yak, page }) => {
        await yak.open('home/start', remember(fetched('refreshing', [pullRequest({}), list.pullRequests[1]], '2020-01-01T00:00:00Z')));
        await expect(rowsOf(page)).toHaveCount(2);
        await expect(page.getByTestId('my-pull-requests-refreshing')).toBeVisible();
    });

    test('says that GitHub did not answer, and asks the job to try again', async ({ yak, page }) => {
        await yak.open('home/start', remember(fetched('unreachable', null)));
        await expect(section(page).getByRole('alert')).toContainText('GitHub did not answer');

        yak.answer('GET', address, { json: fetched('loading', null) });
        await section(page).getByRole('button', { name: 'Try again' }).click();
        expect((await yak.waitForSent('GET', address)).query).toEqual({ retry: '1' });
        await expect(page.getByTestId('my-pull-requests-loading')).toBeVisible();
    });

    test('keeps the last known list and says so when GitHub does not answer', async ({ yak, page }) => {
        await yak.open('home/start', remember(fetched('unreachable', [pullRequest({})])));
        await expect(rowsOf(page)).toHaveCount(1);
        await expect(page.getByTestId('my-pull-requests-stale')).toContainText('Could not reach GitHub');
        await expect(section(page).getByRole('alert')).toHaveCount(0);
    });
});

test('a failed start offers a new branch only when the person wrote a request', async ({ yak, page }) => {
    const failed = (isDefaultRequest: boolean) => (props: { existingWorkRun?: ActionRun | null }): void => {
        props.existingWorkRun = { id: 1, kind: 'resolve-existing-work', status: 'failed', message: 'Pull request #482 is not open.', result: { pullRequest: 482, branch: null, isDefaultRequest }, startedAt: '2026-12-15T09:00:00Z', finishedAt: '2026-12-15T09:00:01Z' };
    };
    const newBranch = page.getByRole('button', { name: 'Start on a new branch instead' });

    await yak.open('thread/working', failed(false));
    await expect(newBranch).toBeVisible();

    await yak.open('thread/working', failed(true));
    await expect(page.getByText('Pull request #482 is not open.')).toBeVisible();
    await expect(newBranch).toHaveCount(0);
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('the picker and the panel fit the screen', async ({ yak, page }) => {
        await openForm(yak, page);
        await page.getByTestId('work-chip').click();
        const box = await page.getByTestId('work-picker').boundingBox();
        expect(box!.x).toBeGreaterThanOrEqual(0);
        expect(box!.x + box!.width).toBeLessThanOrEqual(375);

        await rows(page).filter({ hasText: 'Move billing emails' }).click();
        await expect(page.getByTestId('existing-thread-start-anyway')).toBeInViewport({ ratio: 1 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(375);
    });
});
