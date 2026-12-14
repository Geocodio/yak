import type { Page } from 'playwright/test';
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
        await expect(page.getByTestId('work-note')).toHaveText('Yak adds commits to feat/saved-views, fixes failed checks and answers reviews on #482. It never force-pushes.');
        await expect(description(page)).toHaveAttribute('placeholder', 'What should Yak do next on this work?');

        await description(page).fill('Fix the failed checks');
        await page.getByRole('button', { name: 'Start on #482' }).click();

        const { body } = await yak.waitForSent('POST', '/threads');
        expect(body).toMatchObject({ repo: 'acme/app', pull_request: 482, description: 'Fix the failed checks' });
        expect(body).not.toHaveProperty('branch');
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
        yak.answer('GET', '/threads/new/existing-work', { status: 503, json: {} });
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
    const remember = (pullRequests: OpenPullRequest[] | null) => (props: { myPullRequests: OpenPullRequest[] | null }): void => {
        props.myPullRequests = pullRequests;
    };
    const five = [482, 481, 480, 479, 478].map((number) => pullRequest({ number, title: `Change ${number}` }));

    /** Holds the answer of GitHub back until `give` is called. */
    function heldAnswer(yak: Yak, pullRequests: OpenPullRequest[]): () => void {
        let give = (): void => {};
        const held = new Promise<void>((resolve) => (give = resolve));
        yak.answer('GET', address, async () => {
            await held;

            return { json: { pullRequests } };
        });

        return () => give();
    }

    test('continues one in the text box and opens the thread of another', async ({ yak, page }) => {
        yak.answer('GET', address, { json: { pullRequests: [pullRequest({ failedChecks: 2 }), list.pullRequests[1]] } });
        await yak.open('home/start');

        await expect(section(page)).toContainText('acme/app #482, draft, 2 checks failed');
        await expect(section(page).getByRole('link', { name: 'Open thread of #479' })).toHaveAttribute('href', '/threads/thread01');

        await section(page).getByRole('button', { name: 'Continue #482' }).click();
        await expect(page.getByTestId('work-chip')).toContainText('#482');
        await expect(description(page)).toBeFocused();
    });

    for (const height of [720, 860, 1100]) {
        test(`placeholders become rows and nothing above moves, ${height} px high`, async ({ yak, page }) => {
            await page.setViewportSize({ width: 1280, height });
            const give = heldAnswer(yak, five);
            await yak.open('home/start', remember(null));
            await expect(page.getByRole('status', { name: 'Looking for your open pull requests' })).toBeVisible();
            const places = () => Promise.all([description(page), page.getByTestId('start-examples'), section(page).getByRole('heading')].map(async (part) => (await part.boundingBox())!.y));
            const before = await places();

            give();
            await expect(rowsOf(page)).toHaveCount(5);
            await expect(page.getByTestId('my-pull-requests-loading')).toHaveCount(0);
            expect(await places()).toEqual(before);
        });
    }

    test('leaves when GitHub has none, and stays away when the last answer had none', async ({ yak, page }) => {
        const give = heldAnswer(yak, []);
        await yak.open('home/start', remember(null));
        await expect(section(page)).toBeVisible();
        give();
        await expect(section(page)).toHaveCount(0);

        await yak.open('home/start', remember([]));
        await expect(page.getByTestId('start-examples')).toBeVisible();
        await expect(section(page)).toHaveCount(0);
    });

    test('leaves with reduced motion too', async ({ yak, page }) => {
        await page.emulateMedia({ reducedMotion: 'reduce' });
        yak.answer('GET', address, { json: { pullRequests: [] } });
        await yak.open('home/start', remember(null));
        await yak.waitForSent('GET', address);
        await expect(section(page)).toHaveCount(0);
    });

    test('shows the last known list at once and the new answer after it', async ({ yak, page }) => {
        const give = heldAnswer(yak, [pullRequest({ failedChecks: 1 })]);
        await yak.open('home/start', remember([pullRequest({}), list.pullRequests[1]]));
        await expect(rowsOf(page)).toHaveCount(2);

        give();
        await expect(rowsOf(page)).toHaveCount(1);
        await expect(section(page)).toContainText('1 check failed');
    });

    test('keeps the rows still under the pointer', async ({ yak, page }) => {
        const give = heldAnswer(yak, [list.pullRequests[1]]);
        await yak.open('home/start', remember([pullRequest({})]));
        await section(page).getByRole('button', { name: 'Continue #482' }).hover();

        const answered = page.waitForResponse((response) => response.url().endsWith(address));
        give();
        await (await answered).finished();
        await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => resolve(null))));
        await expect(rowsOf(page)).toContainText('#482');

        await page.getByRole('heading', { name: 'Where to next?' }).hover();
        await expect(rowsOf(page)).toContainText('#479');
    });

    test('says that GitHub did not answer, and tries again', async ({ yak, page }) => {
        yak.answer('GET', address, { status: 503, json: {} });
        await yak.open('home/start', remember(null));
        await expect(section(page).getByRole('alert')).toContainText('GitHub did not answer');

        const give = heldAnswer(yak, [pullRequest({})]);
        await section(page).getByRole('button', { name: 'Try again' }).click();
        await expect(page.getByTestId('my-pull-requests-loading')).toBeVisible();
        await expect(section(page)).toBeFocused();
        give();
        await expect(rowsOf(page)).toHaveCount(1);
    });

    test('keeps the last known list when GitHub does not answer', async ({ yak, page }) => {
        yak.answer('GET', address, { status: 503, json: {} });
        await yak.open('home/start', remember([pullRequest({})]));
        await yak.waitForSent('GET', address);
        await expect(rowsOf(page)).toHaveCount(1);
        await expect(section(page).getByRole('alert')).toHaveCount(0);
    });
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
